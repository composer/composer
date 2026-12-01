<?php declare(strict_types=1);

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\Test\DependencyResolver;

use Composer\Advisory\AuditConfig;
use Composer\DependencyResolver\Decisions;
use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\GenericRule;
use Composer\DependencyResolver\MultiConflictRule;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\PackedRuleWatchGraph;
use Composer\DependencyResolver\PackedSolver;
use Composer\DependencyResolver\Pool;
use Composer\DependencyResolver\Request;
use Composer\DependencyResolver\Rule;
use Composer\DependencyResolver\RuleWatchChain;
use Composer\DependencyResolver\RuleWatchGraph;
use Composer\DependencyResolver\RuleWatchNode;
use Composer\DependencyResolver\Solver;
use Composer\Installer;
use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Package\Link;
use Composer\Package\Locker;
use Composer\Package\Package;
use Composer\Package\RootPackage;
use Composer\Repository\ArrayRepository;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Test\Mock\InstallationManagerMock;
use Composer\Test\TestCase;

class RuleWatchGraphTest extends TestCase
{
    public function testPropagateLiteralMovesWatchesAcrossHeadMiddleAndTailInterspersedWithRetainedNodes(): void
    {
        $pool = $this->createPool(20);
        $graph = new PackedRuleWatchGraph();

        $moveTailRule = new GenericRule([-1, 3, 10], Rule::RULE_LEARNED, 0);
        $disabledRule = new GenericRule([-1, 11], Rule::RULE_LEARNED, 1);
        $disabledRule->disable();
        $moveMiddleRule = new GenericRule([-1, 3, 12], Rule::RULE_LEARNED, 2);
        $satisfiedRule = new GenericRule([-1, 2, 13], Rule::RULE_LEARNED, 3);
        $unitRule = new GenericRule([-1, 14], Rule::RULE_LEARNED, 4);
        $moveHeadRule = new GenericRule([-1, 3, 15], Rule::RULE_LEARNED, 5);

        $moveTailNode = new RuleWatchNode($moveTailRule);
        $disabledNode = new RuleWatchNode($disabledRule);
        $moveMiddleNode = new RuleWatchNode($moveMiddleRule);
        $satisfiedNode = new RuleWatchNode($satisfiedRule);
        $unitNode = new RuleWatchNode($unitRule);
        $moveHeadNode = new RuleWatchNode($moveHeadRule);

        foreach ([$moveTailNode, $disabledNode, $moveMiddleNode, $satisfiedNode, $unitNode, $moveHeadNode] as $node) {
            $graph->insert($node);
        }

        $decisions = new Decisions($pool);
        $decisions->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 100));
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 101));

        self::assertNull($graph->propagateLiteral(1, 3, $decisions));

        // Unit rule decided +14 at level 3 with exact reason rule; disabled, satisfied, and moved rules made no decisions
        self::assertTrue($decisions->satisfy(14));
        self::assertSame(3, $decisions->decisionLevel(14));
        self::assertSame($unitRule, $decisions->decisionRule(14));
        self::assertTrue($decisions->undecided(11));
        self::assertTrue($decisions->undecided(3));
        self::assertTrue($decisions->undecided(10));
        self::assertTrue($decisions->undecided(12));
        self::assertTrue($decisions->undecided(13));
        self::assertTrue($decisions->undecided(15));

        // Satisfied node must not move eagerly during the first propagation
        self::assertSame(-1, $satisfiedNode->watch1);
        self::assertSame(2, $satisfiedNode->watch2);

        // Moved nodes now watch their alternative literals instead of -1
        self::assertSame(10, $moveTailNode->getOtherWatch(3));
        self::assertSame(12, $moveMiddleNode->getOtherWatch(3));
        self::assertSame(15, $moveHeadNode->getOtherWatch(3));

        // Each moved node is reachable from its new watch literal
        $expectedMovedRules = [
            10 => $moveTailRule,
            12 => $moveMiddleRule,
            15 => $moveHeadRule,
        ];
        foreach ($expectedMovedRules as $movedLiteral => $expectedRule) {
            $checkDecisions = new Decisions($pool);
            $checkDecisions->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 102));
            $checkDecisions->decide(-$movedLiteral, 2, new GenericRule([-$movedLiteral], Rule::RULE_LEARNED, 103));
            self::assertNull($graph->propagateLiteral(-$movedLiteral, 4, $checkDecisions));
            self::assertTrue($checkDecisions->satisfy(3), 'Moved rule should propagate +3 when -'.$movedLiteral.' is decided');
            self::assertSame(4, $checkDecisions->decisionLevel(3));
            self::assertSame($expectedRule, $checkDecisions->decisionRule(3));
        }

        // Re-enabling disabledRule and propagating +1 on fresh decisions exercises all retained nodes
        // while proving moved nodes were actually removed from -1 (no conflict even with -3, -10, -12, -15 decided)
        $disabledRule->enable();
        $recheck = new Decisions($pool);
        $recheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 104));
        $recheck->decide(-10, 1, new GenericRule([-10], Rule::RULE_LEARNED, 105));
        $recheck->decide(-12, 1, new GenericRule([-12], Rule::RULE_LEARNED, 106));
        $recheck->decide(-15, 1, new GenericRule([-15], Rule::RULE_LEARNED, 107));
        $recheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 108));

        self::assertNull($graph->propagateLiteral(1, 5, $recheck));
        self::assertTrue($recheck->satisfy(11));
        self::assertSame(5, $recheck->decisionLevel(11));
        self::assertSame($disabledRule, $recheck->decisionRule(11));
        self::assertTrue($recheck->satisfy(14));
        self::assertSame(5, $recheck->decisionLevel(14));
        self::assertSame($unitRule, $recheck->decisionRule(14));
        self::assertSame(13, $satisfiedNode->getOtherWatch(2));
    }

    public function testPropagateLiteralMovesWatch2AndPropagatesFromNewWatch(): void
    {
        $pool = $this->createPool(10);
        $graph = new PackedRuleWatchGraph();

        // Sorted literals are [-2, -1, 3], so watch1 = -2 and watch2 = -1
        $rule = new GenericRule([-2, -1, 3], Rule::RULE_LEARNED, 0);
        $node = new RuleWatchNode($rule);
        self::assertSame(-2, $node->watch1);
        self::assertSame(-1, $node->watch2);
        $graph->insert($node);

        $decisions = new Decisions($pool);
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($graph->propagateLiteral(1, 3, $decisions));
        self::assertSame(-2, $node->watch1);
        self::assertSame(3, $node->watch2);

        // Verify propagation from the moved watch2 literal (3) decides -2 with level and reason
        $check = new Decisions($pool);
        $check->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 101));
        $check->decide(-3, 2, new GenericRule([-3], Rule::RULE_LEARNED, 102));
        self::assertNull($graph->propagateLiteral(-3, 4, $check));
        self::assertTrue($check->satisfy(-2));
        self::assertSame(4, $check->decisionLevel(-2));
        self::assertSame($rule, $check->decisionRule(-2));

        // Verify source literal -1 no longer holds a stale entry for $rule
        $staleCheck = new Decisions($pool);
        $staleCheck->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 103));
        $staleCheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 104));
        $staleCheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 105));
        self::assertNull($graph->propagateLiteral(1, 2, $staleCheck));
    }

    /**
     * @dataProvider provideGraphFactories
     * @param callable(): RuleWatchGraph $factory
     */
    public function testPropagateLiteralSelectsAlreadySatisfiedAlternativePastFalsifiedAlternative(callable $factory): void
    {
        $pool = $this->createPool(10);
        $graph = $factory();

        // Initially watches -1 and 2; literal 3 will be falsified while literal 4 is already satisfied
        $rule = new GenericRule([-1, 2, 3, 4], Rule::RULE_LEARNED, 0);
        $node = new RuleWatchNode($rule);
        $graph->insert($node);

        $decisions = new Decisions($pool);
        $decisions->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 100));
        $decisions->decide(4, 1, new GenericRule([4], Rule::RULE_LEARNED, 101));
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 102));

        self::assertNull($graph->propagateLiteral(1, 2, $decisions));
        self::assertTrue($decisions->undecided(2));
        self::assertSame(4, $node->watch1);
        self::assertSame(2, $node->watch2);

        // Verify rule moved onto literal 4 and propagates +2 when -4 is decided alongside +1 and -3
        $check = new Decisions($pool);
        $check->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 103));
        $check->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 104));
        $check->decide(-4, 2, new GenericRule([-4], Rule::RULE_LEARNED, 105));
        self::assertNull($graph->propagateLiteral(-4, 5, $check));
        self::assertTrue($check->satisfy(2));
        self::assertSame(5, $check->decisionLevel(2));
        self::assertSame($rule, $check->decisionRule(2));

        // Verify source literal -1 no longer holds a stale entry
        $staleCheck = new Decisions($pool);
        $staleCheck->decide(-2, 1, new GenericRule([-2], Rule::RULE_LEARNED, 106));
        $staleCheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 107));
        $staleCheck->decide(-4, 1, new GenericRule([-4], Rule::RULE_LEARNED, 108));
        $staleCheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 109));
        self::assertNull($graph->propagateLiteral(1, 2, $staleCheck));
    }

    /**
     * @dataProvider provideGraphFactories
     * @param callable(): RuleWatchGraph $factory
     */
    public function testBothWatchesStartingOnSameLiteralViaWatch2OnHighestMoveToDistinctLiterals(callable $factory): void
    {
        $pool = $this->createPool(10);
        $graph = $factory();

        $rule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $node = new RuleWatchNode($rule);

        // Decide -1 at a higher level than 2 so watch2OnHighest places watch2 on -1 too
        $setup = new Decisions($pool);
        $setup->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 100));
        $setup->decide(-1, 3, new GenericRule([-1], Rule::RULE_LEARNED, 101));
        $node->watch2OnHighest($setup);
        self::assertSame(-1, $node->watch1);
        self::assertSame(-1, $node->watch2);

        $graph->insert($node);

        $decisions = new Decisions($pool);
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 102));
        self::assertNull($graph->propagateLiteral(1, 2, $decisions));
        self::assertSame(2, $node->watch1);
        self::assertSame(3, $node->watch2);

        // Propagation from -2 decides +3
        $checkFrom2 = new Decisions($pool);
        $checkFrom2->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 103));
        $checkFrom2->decide(-2, 2, new GenericRule([-2], Rule::RULE_LEARNED, 104));
        self::assertNull($graph->propagateLiteral(-2, 4, $checkFrom2));
        self::assertTrue($checkFrom2->satisfy(3));
        self::assertSame(4, $checkFrom2->decisionLevel(3));
        self::assertSame($rule, $checkFrom2->decisionRule(3));

        // Propagation from -3 decides +2
        $checkFrom3 = new Decisions($pool);
        $checkFrom3->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 105));
        $checkFrom3->decide(-3, 2, new GenericRule([-3], Rule::RULE_LEARNED, 106));
        self::assertNull($graph->propagateLiteral(-3, 5, $checkFrom3));
        self::assertTrue($checkFrom3->satisfy(2));
        self::assertSame(5, $checkFrom3->decisionLevel(2));
        self::assertSame($rule, $checkFrom3->decisionRule(2));

        // Source literal -1 no longer holds either watch slot
        $staleCheck = new Decisions($pool);
        $staleCheck->decide(-2, 1, new GenericRule([-2], Rule::RULE_LEARNED, 107));
        $staleCheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 108));
        $staleCheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 109));
        self::assertNull($graph->propagateLiteral(1, 2, $staleCheck));
    }

    public function testReappendingAfterWatchRemovalKeepsListConsistentAndPropagates(): void
    {
        $pool = $this->createPool(25);
        $graph = new PackedRuleWatchGraph();

        // Partially empty -1 (2 moved, 1 retained), then both insert() and move into -1
        $graph->insert(new RuleWatchNode(new GenericRule([-1, 3, 10], Rule::RULE_LEARNED, 0)));
        $retainedRule = new GenericRule([-1, 11], Rule::RULE_LEARNED, 1);
        $graph->insert(new RuleWatchNode($retainedRule));
        $graph->insert(new RuleWatchNode(new GenericRule([-1, 3, 12], Rule::RULE_LEARNED, 2)));
        // Sorted literals are [-20, -19, -1], so it initially watches -20 and -19 (not -1)
        $moveIntoRule = new GenericRule([-20, -19, -1], Rule::RULE_LEARNED, 3);
        $moveIntoNode = new RuleWatchNode($moveIntoRule);
        $graph->insert($moveIntoNode);

        $decisions = new Decisions($pool);
        $decisions->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($graph->propagateLiteral(1, 2, $decisions));
        self::assertTrue($decisions->satisfy(11));
        self::assertSame(2, $decisions->decisionLevel(11));
        self::assertSame($retainedRule, $decisions->decisionRule(11));

        // Move [-20, -19, -1] from -20 onto -1 by deciding +20
        $moveBackDecisions = new Decisions($pool);
        $moveBackDecisions->decide(20, 1, new GenericRule([20], Rule::RULE_LEARNED, 101));
        self::assertNull($graph->propagateLiteral(20, 2, $moveBackDecisions));
        self::assertSame(-1, $moveIntoNode->getOtherWatch(-19));

        // Also insert a new learned rule watching -1
        $newRule = new GenericRule([-1, 14], Rule::RULE_LEARNED, 4);
        $graph->insert(new RuleWatchNode($newRule));

        // Propagating +1 on fresh decisions with +20 decided (and moved rules falsified) must reach all active rules without conflict
        $recheck = new Decisions($pool);
        $recheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 102));
        $recheck->decide(-10, 1, new GenericRule([-10], Rule::RULE_LEARNED, 103));
        $recheck->decide(-12, 1, new GenericRule([-12], Rule::RULE_LEARNED, 104));
        $recheck->decide(20, 1, new GenericRule([20], Rule::RULE_LEARNED, 105));
        $recheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 106));
        self::assertNull($graph->propagateLiteral(1, 3, $recheck));

        self::assertTrue($recheck->satisfy(11));
        self::assertSame(3, $recheck->decisionLevel(11));
        self::assertSame($retainedRule, $recheck->decisionRule(11));
        self::assertTrue($recheck->satisfy(-19));
        self::assertSame(3, $recheck->decisionLevel(-19));
        self::assertSame($moveIntoRule, $recheck->decisionRule(-19));
        self::assertTrue($recheck->satisfy(14));
        self::assertSame(3, $recheck->decisionLevel(14));
        self::assertSame($newRule, $recheck->decisionRule(14));

        // Emptying a single-element watch list completely and re-inserting into it also works
        // Falsifying 3 and 10 ensures a stale source entry for [-1, 3, 10] would fail with a conflict
        $emptyGraph = new PackedRuleWatchGraph();
        $emptyGraph->insert(new RuleWatchNode(new GenericRule([-1, 3, 10], Rule::RULE_LEARNED, 10)));

        $d1 = new Decisions($pool);
        $d1->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 107));
        self::assertNull($emptyGraph->propagateLiteral(1, 1, $d1));

        $reinsertedRule = new GenericRule([-1, 15], Rule::RULE_LEARNED, 11);
        $emptyGraph->insert(new RuleWatchNode($reinsertedRule));
        $d2 = new Decisions($pool);
        $d2->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 108));
        $d2->decide(-10, 1, new GenericRule([-10], Rule::RULE_LEARNED, 109));
        $d2->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 110));
        self::assertNull($emptyGraph->propagateLiteral(1, 4, $d2));
        self::assertTrue($d2->satisfy(15));
        self::assertSame(4, $d2->decisionLevel(15));
        self::assertSame($reinsertedRule, $d2->decisionRule(15));
    }

    public function testEarlyConflictReturnPreservesMovedUnvisitedAndConflictingNodes(): void
    {
        $pool = $this->createPool(15);
        $graph = new PackedRuleWatchGraph();

        $unvisitedRule = new GenericRule([-1, 10], Rule::RULE_LEARNED, 0);
        $conflictingRule = new GenericRule([-1, 11], Rule::RULE_LEARNED, 1);
        $movedBeforeConflictRule = new GenericRule([-1, 3, 12], Rule::RULE_LEARNED, 2);

        $graph->insert(new RuleWatchNode($unvisitedRule));
        $graph->insert(new RuleWatchNode($conflictingRule));
        $graph->insert(new RuleWatchNode($movedBeforeConflictRule));

        $decisions = new Decisions($pool);
        $decisions->decide(-11, 1, new GenericRule([-11], Rule::RULE_LEARNED, 100));
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 101));

        self::assertSame($conflictingRule, $graph->propagateLiteral(1, 2, $decisions));
        self::assertTrue($decisions->undecided(10));

        // After backtracking to fresh decisions:
        // 1) Moved node propagates from its new watch literal 12
        $movedCheck = new Decisions($pool);
        $movedCheck->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 102));
        $movedCheck->decide(-12, 2, new GenericRule([-12], Rule::RULE_LEARNED, 103));
        self::assertNull($graph->propagateLiteral(-12, 3, $movedCheck));
        self::assertTrue($movedCheck->satisfy(3));
        self::assertSame(3, $movedCheck->decisionLevel(3));
        self::assertSame($movedBeforeConflictRule, $movedCheck->decisionRule(3));

        // 2) Both conflicting and unvisited nodes remain on -1, and falsifying 3 & 12 proves moved node was removed
        $retainedCheck = new Decisions($pool);
        $retainedCheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 104));
        $retainedCheck->decide(-12, 1, new GenericRule([-12], Rule::RULE_LEARNED, 105));
        $retainedCheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 106));
        self::assertNull($graph->propagateLiteral(1, 4, $retainedCheck));
        self::assertTrue($retainedCheck->satisfy(10));
        self::assertSame(4, $retainedCheck->decisionLevel(10));
        self::assertSame($unvisitedRule, $retainedCheck->decisionRule(10));
        self::assertTrue($retainedCheck->satisfy(11));
        self::assertSame(4, $retainedCheck->decisionLevel(11));
        self::assertSame($conflictingRule, $retainedCheck->decisionRule(11));
    }

    public function testMultiConflictRulePropagationConflictAndInteractionWithWatchMoves(): void
    {
        $pool = $this->createPool(15);
        $graph = new PackedRuleWatchGraph();

        $moveBeforeRule = new GenericRule([-1, 4, 10], Rule::RULE_LEARNED, 0);
        // Sorted literals are [-3, -2, -1]
        $multiRule = new MultiConflictRule([-1, -2, -3], Rule::RULE_PACKAGE_SAME_NAME, 'pkg/a');
        $moveAfterRule = new GenericRule([-1, 4, 11], Rule::RULE_LEARNED, 1);

        $graph->insert(new RuleWatchNode($moveBeforeRule));
        $graph->insert(new RuleWatchNode($multiRule));
        $graph->insert(new RuleWatchNode($moveAfterRule));

        $decisions = new Decisions($pool);
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($graph->propagateLiteral(1, 4, $decisions));
        self::assertTrue($decisions->satisfy(-2));
        self::assertSame(4, $decisions->decisionLevel(-2));
        self::assertSame($multiRule, $decisions->decisionRule(-2));
        self::assertTrue($decisions->satisfy(-3));
        self::assertSame(4, $decisions->decisionLevel(-3));
        self::assertSame($multiRule, $decisions->decisionRule(-3));

        // MultiConflictRule remains intact on -1, decides -3 before hitting conflict on -2, and returns conflict
        $conflictDecisions = new Decisions($pool);
        $conflictDecisions->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 101));
        $conflictDecisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 102));
        self::assertSame($multiRule, $graph->propagateLiteral(1, 2, $conflictDecisions));
        self::assertTrue($conflictDecisions->satisfy(-3));
        self::assertSame(2, $conflictDecisions->decisionLevel(-3));
        self::assertSame($multiRule, $conflictDecisions->decisionRule(-3));

        // MultiConflictRule watches -2 and skips already-satisfied -3 without overwriting its earlier metadata
        $earlierRule = new GenericRule([-3], Rule::RULE_LEARNED, 99);
        $secondLitDecisions = new Decisions($pool);
        $secondLitDecisions->decide(-3, 1, $earlierRule);
        $secondLitDecisions->decide(2, 2, new GenericRule([2], Rule::RULE_LEARNED, 103));
        self::assertNull($graph->propagateLiteral(2, 3, $secondLitDecisions));
        self::assertTrue($secondLitDecisions->satisfy(-1));
        self::assertSame(3, $secondLitDecisions->decisionLevel(-1));
        self::assertSame($multiRule, $secondLitDecisions->decisionRule(-1));
        self::assertTrue($secondLitDecisions->satisfy(-3));
        self::assertSame(1, $secondLitDecisions->decisionLevel(-3));
        self::assertSame($earlierRule, $secondLitDecisions->decisionRule(-3));

        // MultiConflictRule watches -3
        $thirdLitDecisions = new Decisions($pool);
        $thirdLitDecisions->decide(3, 2, new GenericRule([3], Rule::RULE_LEARNED, 104));
        self::assertNull($graph->propagateLiteral(3, 5, $thirdLitDecisions));
        self::assertTrue($thirdLitDecisions->satisfy(-1));
        self::assertSame(5, $thirdLitDecisions->decisionLevel(-1));
        self::assertSame($multiRule, $thirdLitDecisions->decisionRule(-1));
        self::assertTrue($thirdLitDecisions->satisfy(-2));
        self::assertSame(5, $thirdLitDecisions->decisionLevel(-2));
        self::assertSame($multiRule, $thirdLitDecisions->decisionRule(-2));

        // Both GenericRules surrounding MultiConflictRule moved cleanly to their new watches
        $expectedMovedRules = [
            10 => $moveBeforeRule,
            11 => $moveAfterRule,
        ];
        foreach ($expectedMovedRules as $movedLiteral => $expectedRule) {
            $movedDecisions = new Decisions($pool);
            $movedDecisions->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 105));
            $movedDecisions->decide(-$movedLiteral, 2, new GenericRule([-$movedLiteral], Rule::RULE_LEARNED, 106));
            self::assertNull($graph->propagateLiteral(-$movedLiteral, 6, $movedDecisions));
            self::assertTrue($movedDecisions->satisfy(4));
            self::assertSame(6, $movedDecisions->decisionLevel(4));
            self::assertSame($expectedRule, $movedDecisions->decisionRule(4));
        }
    }

    public function testAssertionsAreIgnoredAndUnwatchedLiteralsReturnNull(): void
    {
        $pool = $this->createPool(5);
        $graph = new PackedRuleWatchGraph();

        $graph->insert(new RuleWatchNode(new GenericRule([-1], Rule::RULE_LEARNED, 0)));

        $decisions = new Decisions($pool);
        $decisions->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($graph->propagateLiteral(1, 1, $decisions));
        self::assertCount(1, $decisions);

        $decisions->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 101));
        self::assertNull($graph->propagateLiteral(2, 1, $decisions));
        self::assertCount(2, $decisions);
    }

    /**
     * @dataProvider provideGraphFactories
     * @param callable(): RuleWatchGraph $factory
     */
    public function testConflictPriorityPreservesNewestFirstOrderAfterMoves(callable $factory): void
    {
        $pool = $this->createPool(15);
        $graph = $factory();

        // Inserting the movable tail rule BEFORE the older retained rule ensures swap-pop would invert
        // conflict order (swapping newerConflictRule behind olderConflictRule), while list removal preserves it
        $moveTailRule = new GenericRule([-1, 3, 4], Rule::RULE_LEARNED, 0);
        $olderConflictRule = new GenericRule([-1, 2], Rule::RULE_LEARNED, 1);
        $newerConflictRule = new GenericRule([-1, 5], Rule::RULE_LEARNED, 2);
        $olderDestRule = new GenericRule([4, 8], Rule::RULE_LEARNED, 3);

        $graph->insert(new RuleWatchNode($moveTailRule));
        $graph->insert(new RuleWatchNode($olderConflictRule));
        $graph->insert(new RuleWatchNode($newerConflictRule));
        $graph->insert(new RuleWatchNode($olderDestRule));

        // First pass retains both [-1, 5] and [-1, 2] while moving [-1, 3, 4] from the tail to 4
        $firstPass = new Decisions($pool);
        $firstPass->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 100));
        $firstPass->decide(5, 1, new GenericRule([5], Rule::RULE_LEARNED, 101));
        $firstPass->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 102));
        self::assertNull($graph->propagateLiteral(1, 2, $firstPass));

        // Replay with both +2 and +5 falsified must still hit newer [-1, 5] before older [-1, 2]
        $replay = new Decisions($pool);
        $replay->decide(-2, 1, new GenericRule([-2], Rule::RULE_LEARNED, 103));
        $replay->decide(-5, 1, new GenericRule([-5], Rule::RULE_LEARNED, 104));
        $replay->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 105));
        self::assertSame($newerConflictRule, $graph->propagateLiteral(1, 2, $replay));

        // Destination literal 4 must have the moved rule [-1, 3, 4] prepended ahead of older [4, 8]
        $destReplay = new Decisions($pool);
        $destReplay->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 106));
        $destReplay->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 107));
        $destReplay->decide(-8, 1, new GenericRule([-8], Rule::RULE_LEARNED, 108));
        $destReplay->decide(-4, 2, new GenericRule([-4], Rule::RULE_LEARNED, 109));
        self::assertSame($moveTailRule, $graph->propagateLiteral(-4, 2, $destReplay));
    }

    public function testDrainingWatchBucketRemovesKeyAndMatchesFreshGraphMemory(): void
    {
        $pool = $this->createPool(10);
        $watchCount = 65536;

        $drainRules = [];
        $liveRules = [];
        for ($i = 0; $i < $watchCount; $i++) {
            $drainRules[] = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, $i);
            $liveRules[] = new GenericRule([2, 3], Rule::RULE_LEARNED, $i);
        }

        // Pre-warm classes before measuring memory so isolated --filter runs do not include autoload overhead
        $decisions = new Decisions($pool);
        $decisions->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 100000));
        $warmGraph = new PackedRuleWatchGraph();
        $warmGraph->insert(new RuleWatchNode($drainRules[0]));
        unset($warmGraph);

        gc_collect_cycles();
        $baseMem = memory_get_usage();
        $drainedGraph = new PackedRuleWatchGraph();
        foreach ($drainRules as $rule) {
            $drainedGraph->insert(new RuleWatchNode($rule));
        }
        self::assertNull($drainedGraph->propagateLiteral(1, 1, $decisions));
        unset($decisions);
        gc_collect_cycles();
        $drainedMem = memory_get_usage() - $baseMem;

        // Verify the drained key -1 is completely absent (not lingering as null)
        $hasWatchHeadKey = \Closure::bind(static function (PackedRuleWatchGraph $g, int $literal): bool {
            return \array_key_exists($literal, $g->watchHeads);
        }, null, PackedRuleWatchGraph::class);
        self::assertFalse($hasWatchHeadKey($drainedGraph, -1));
        self::assertTrue($hasWatchHeadKey($drainedGraph, 2));
        self::assertTrue($hasWatchHeadKey($drainedGraph, 3));

        // Re-inserting into the drained literal propagates cleanly with zero stale entries
        $newRule = new GenericRule([-1, 5], Rule::RULE_LEARNED, 100001);
        $drainedGraph->insert(new RuleWatchNode($newRule));
        $recheck = new Decisions($pool);
        $recheck->decide(-2, 1, new GenericRule([-2], Rule::RULE_LEARNED, 100002));
        $recheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 100003));
        $recheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 100004));
        self::assertNull($drainedGraph->propagateLiteral(1, 3, $recheck));
        self::assertTrue($recheck->satisfy(5));
        self::assertSame(3, $recheck->decisionLevel(5));
        self::assertSame($newRule, $recheck->decisionRule(5));

        unset($drainedGraph, $recheck);
        $this->requireZendMemoryAccounting();

        // Compare against a fresh PackedRuleWatchGraph populated directly with the same 65,536 rules (131,072 live watch slots)
        gc_collect_cycles();
        $freshBaseMem = memory_get_usage();
        $freshGraph = new PackedRuleWatchGraph();
        foreach ($liveRules as $rule) {
            $freshGraph->insert(new RuleWatchNode($rule));
        }
        gc_collect_cycles();
        $freshMem = memory_get_usage() - $freshBaseMem;

        self::assertLessThan(65536, abs($drainedMem - $freshMem));
    }

    public function testDrainingManyDistinctWatchBucketsCompactsWatchHeadsMemory(): void
    {
        $bucketCount = 20000;
        $pool = $this->createPool($bucketCount + 10);

        $survivingRuleA = new GenericRule([2, 4], Rule::RULE_LEARNED, 90001);
        $survivingRuleB = new GenericRule([2, 5], Rule::RULE_LEARNED, 90002);

        $drainRules = [$survivingRuleA, $survivingRuleB];
        $liveRules = [$survivingRuleA, $survivingRuleB];
        for ($i = 0; $i < $bucketCount; $i++) {
            $src = -($i + 10);
            $drainRules[] = new GenericRule([$src, 2, 3], Rule::RULE_LEARNED, $i);
            $liveRules[] = new GenericRule([2, 3], Rule::RULE_LEARNED, $i);
        }

        // Pre-warm classes before measuring memory
        $warm = new PackedRuleWatchGraph();
        $warm->insert(new RuleWatchNode($drainRules[0]));
        $warmDecisions = new Decisions($pool);
        unset($warm, $warmDecisions);

        $drainedGraph = new PackedRuleWatchGraph();
        foreach ($drainRules as $rule) {
            $drainedGraph->insert(new RuleWatchNode($rule));
        }
        $decisions = new Decisions($pool);
        for ($i = 0; $i < $bucketCount; $i++) {
            $lit = $i + 10;
            $decisions->decide($lit, 1, new GenericRule([$lit], Rule::RULE_LEARNED, 100000 + $i));
            self::assertNull($drainedGraph->propagateLiteral($lit, 1, $decisions));
        }
        unset($decisions);

        $inspectHeads = \Closure::bind(static function (PackedRuleWatchGraph $g): array {
            return $g->watchHeads;
        }, null, PackedRuleWatchGraph::class);
        $heads = $inspectHeads($drainedGraph);
        self::assertCount(4, $heads);
        self::assertFalse(\array_key_exists(-10, $heads));
        self::assertFalse(\array_key_exists(-10010, $heads));
        self::assertFalse(\array_key_exists(-($bucketCount + 9), $heads));
        self::assertTrue(\array_key_exists(2, $heads));
        self::assertTrue(\array_key_exists(3, $heads));
        self::assertTrue(\array_key_exists(4, $heads));
        self::assertTrue(\array_key_exists(5, $heads));
        unset($heads);

        // Surviving multi-node chain on literal 2 must still propagate both distinct rules after compaction
        $survivingDecisions = new Decisions($pool);
        $survivingDecisions->decide(3, 1, new GenericRule([3], Rule::RULE_LEARNED, 200000));
        $survivingDecisions->decide(-2, 2, new GenericRule([-2], Rule::RULE_LEARNED, 200001));
        self::assertNull($drainedGraph->propagateLiteral(-2, 4, $survivingDecisions));
        self::assertTrue($survivingDecisions->satisfy(4));
        self::assertSame(4, $survivingDecisions->decisionLevel(4));
        self::assertSame($survivingRuleA, $survivingDecisions->decisionRule(4));
        self::assertTrue($survivingDecisions->satisfy(5));
        self::assertSame(4, $survivingDecisions->decisionLevel(5));
        self::assertSame($survivingRuleB, $survivingDecisions->decisionRule(5));
        unset($survivingDecisions);
        $this->requireZendMemoryAccounting();

        // Measure exact retained memory owned by $drainedGraph vs an equivalent fresh PackedRuleWatchGraph
        gc_collect_cycles();
        $beforeUnsetDrained = memory_get_usage();
        unset($drainedGraph);
        gc_collect_cycles();
        $drainedFreed = $beforeUnsetDrained - memory_get_usage();

        $freshGraph = new PackedRuleWatchGraph();
        foreach ($liveRules as $rule) {
            $freshGraph->insert(new RuleWatchNode($rule));
        }
        gc_collect_cycles();
        $beforeUnsetFresh = memory_get_usage();
        unset($freshGraph);
        gc_collect_cycles();
        $freshFreed = $beforeUnsetFresh - memory_get_usage();

        self::assertLessThan(16384, abs($drainedFreed - $freshFreed));
    }

    public function testChunkedSlotStorageAvoidsDoublingMemorySpikeAcross65536Slots(): void
    {
        $pool = $this->createPool(5005);
        $packedGraph = new PackedRuleWatchGraph();

        // Fill exactly 65,536 slots (32,768 2-watch rules = 16 full chunks of 4,096 slots)
        for ($i = 0; $i < 32768; $i++) {
            $packedGraph->insert(new RuleWatchNode(new GenericRule([-($i % 2000 + 1), ($i % 2000) + 2001, 5000], Rule::RULE_LEARNED, $i)));
        }

        // Pre-construct the 32,769th clause node before measuring the exact slot-boundary crossing
        $boundaryRule = new GenericRule([-5001, 5002], Rule::RULE_LEARNED, 99999);
        $boundaryNode = new RuleWatchNode($boundaryRule);

        gc_collect_cycles();
        $canResetPeak = \function_exists('memory_reset_peak_usage');
        if ($canResetPeak) {
            \memory_reset_peak_usage(); // @phpstan-ignore function.notFound (exists on PHP >= 8.2)
        }
        $beforeBoundary = \memory_get_usage();
        $packedGraph->insert($boundaryNode);
        $afterBoundary = \memory_get_usage();
        $peakAfterBoundary = \memory_get_peak_usage();

        // Verify propagation works for both slot 65,536 (-5001) and slot 65,537 (5002) in chunk 16
        $boundaryDecisions = new Decisions($pool);
        $boundaryDecisions->decide(5001, 2, new GenericRule([5001], Rule::RULE_LEARNED, 100000));
        self::assertNull($packedGraph->propagateLiteral(5001, 3, $boundaryDecisions));
        self::assertTrue($boundaryDecisions->satisfy(5002));
        self::assertSame(3, $boundaryDecisions->decisionLevel(5002));
        self::assertSame($boundaryRule, $boundaryDecisions->decisionRule(5002));

        $boundaryDecisionsSecondWatch = new Decisions($pool);
        $boundaryDecisionsSecondWatch->decide(-5002, 2, new GenericRule([-5002], Rule::RULE_LEARNED, 100001));
        self::assertNull($packedGraph->propagateLiteral(-5002, 4, $boundaryDecisionsSecondWatch));
        self::assertTrue($boundaryDecisionsSecondWatch->satisfy(-5001));
        self::assertSame(4, $boundaryDecisionsSecondWatch->decisionLevel(-5001));
        self::assertSame($boundaryRule, $boundaryDecisionsSecondWatch->decisionRule(-5001));

        $this->requireZendMemoryAccounting();

        // Crossing 65,536 -> 65,538 slots allocates a small new chunk instead of doubling a 65,536-entry flat array (>2 MB)
        self::assertLessThan(262144, $afterBoundary - $beforeBoundary);
        if ($canResetPeak) {
            self::assertLessThan(262144, $peakAfterBoundary - $beforeBoundary);
        }
    }

    public function testSameLiteralMoveWatchMovesNonHeadNodeToHeadAndPreservesSuccessorsOnBothGraphs(): void
    {
        $pool = $this->createPool(15);

        // 1) Base RuleWatchGraph (via subclass exposing protected moveWatch and watchChains)
        $baseGraph = new class extends RuleWatchGraph {
            public function seekAndMoveWatch(int $literal, int $offset, RuleWatchNode $node): void
            {
                $this->watchChains[$literal]->seek($offset);
                $this->moveWatch($literal, $literal, $node);
            }
        };

        $baseOlderRule = new GenericRule([-7, 8], Rule::RULE_LEARNED, 0);
        $baseNewerRule = new GenericRule([-7, 9], Rule::RULE_LEARNED, 1);
        $baseOlderNode = new RuleWatchNode($baseOlderRule);
        $baseNewerNode = new RuleWatchNode($baseNewerRule);
        $baseGraph->insert($baseOlderNode);
        $baseGraph->insert($baseNewerNode);

        // Offset 1 is $baseOlderNode (behind $baseNewerNode); moving -7 -> -7 prepends it to head
        $baseGraph->seekAndMoveWatch(-7, 1, $baseOlderNode);

        $baseConflict = new Decisions($pool);
        $baseConflict->decide(-8, 1, new GenericRule([-8], Rule::RULE_LEARNED, 100));
        $baseConflict->decide(-9, 1, new GenericRule([-9], Rule::RULE_LEARNED, 101));
        $baseConflict->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 102));
        self::assertSame($baseOlderRule, $baseGraph->propagateLiteral(7, 2, $baseConflict));

        // Non-conflicting replay proves successor chain ($baseOlderNode -> $baseNewerNode) is intact
        $baseFull = new Decisions($pool);
        $baseFull->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 103));
        self::assertNull($baseGraph->propagateLiteral(7, 3, $baseFull));
        self::assertTrue($baseFull->satisfy(8));
        self::assertSame(3, $baseFull->decisionLevel(8));
        self::assertSame($baseOlderRule, $baseFull->decisionRule(8));
        self::assertTrue($baseFull->satisfy(9));
        self::assertSame(3, $baseFull->decisionLevel(9));
        self::assertSame($baseNewerRule, $baseFull->decisionRule(9));

        // Same-literal moveWatch on the already-head node keeps traversal acyclic and reaches both nodes
        $baseGraph->seekAndMoveWatch(-7, 0, $baseOlderNode);
        $baseHeadReplay = new Decisions($pool);
        $baseHeadReplay->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 104));
        self::assertNull($baseGraph->propagateLiteral(7, 4, $baseHeadReplay));
        self::assertTrue($baseHeadReplay->satisfy(8));
        self::assertTrue($baseHeadReplay->satisfy(9));

        // 2) PackedRuleWatchGraph matches base remove-and-prepend conflict priority and successor links
        $packedGraph = new PackedRuleWatchGraph();
        $packedOlderRule = new GenericRule([-7, 8], Rule::RULE_LEARNED, 2);
        $packedNewerRule = new GenericRule([-7, 9], Rule::RULE_LEARNED, 3);
        $packedOlderNode = new RuleWatchNode($packedOlderRule);
        $packedNewerNode = new RuleWatchNode($packedNewerRule);
        $packedGraph->insert($packedOlderNode);
        $packedGraph->insert($packedNewerNode);

        $callMoveWatch = \Closure::bind(static function (PackedRuleWatchGraph $g, int $from, int $to, RuleWatchNode $node): void {
            $g->moveWatch($from, $to, $node);
        }, null, PackedRuleWatchGraph::class);

        $callMoveWatch($packedGraph, -7, -7, $packedOlderNode);
        self::assertSame(-7, $packedOlderNode->watch1);
        self::assertSame(8, $packedOlderNode->watch2);

        $packedConflict = new Decisions($pool);
        $packedConflict->decide(-8, 1, new GenericRule([-8], Rule::RULE_LEARNED, 105));
        $packedConflict->decide(-9, 1, new GenericRule([-9], Rule::RULE_LEARNED, 106));
        $packedConflict->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 107));
        self::assertSame($packedOlderRule, $packedGraph->propagateLiteral(7, 2, $packedConflict));

        // Non-conflicting replay proves successor chain was not severed
        $packedFull = new Decisions($pool);
        $packedFull->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 108));
        self::assertNull($packedGraph->propagateLiteral(7, 3, $packedFull));
        self::assertTrue($packedFull->satisfy(8));
        self::assertSame(3, $packedFull->decisionLevel(8));
        self::assertSame($packedOlderRule, $packedFull->decisionRule(8));
        self::assertTrue($packedFull->satisfy(9));
        self::assertSame(3, $packedFull->decisionLevel(9));
        self::assertSame($packedNewerRule, $packedFull->decisionRule(9));

        // Same-literal moveWatch on already-head node in multi-node bucket stays acyclic and reaches both nodes
        $callMoveWatch($packedGraph, -7, -7, $packedOlderNode);
        $packedHeadReplay = new Decisions($pool);
        $packedHeadReplay->decide(7, 2, new GenericRule([7], Rule::RULE_LEARNED, 109));
        self::assertNull($packedGraph->propagateLiteral(7, 4, $packedHeadReplay));
        self::assertTrue($packedHeadReplay->satisfy(8));
        self::assertSame(4, $packedHeadReplay->decisionLevel(8));
        self::assertSame($packedOlderRule, $packedHeadReplay->decisionRule(8));
        self::assertTrue($packedHeadReplay->satisfy(9));
        self::assertSame(4, $packedHeadReplay->decisionLevel(9));
        self::assertSame($packedNewerRule, $packedHeadReplay->decisionRule(9));

        // Same-literal moveWatch on a singleton watch bucket stays acyclic and propagates cleanly
        $singletonGraph = new PackedRuleWatchGraph();
        $singletonRule = new GenericRule([-5, 6], Rule::RULE_LEARNED, 4);
        $singletonNode = new RuleWatchNode($singletonRule);
        $singletonGraph->insert($singletonNode);
        $callMoveWatch($singletonGraph, -5, -5, $singletonNode);

        $singletonDecisions = new Decisions($pool);
        $singletonDecisions->decide(5, 2, new GenericRule([5], Rule::RULE_LEARNED, 110));
        self::assertNull($singletonGraph->propagateLiteral(5, 3, $singletonDecisions));
        self::assertTrue($singletonDecisions->satisfy(6));
        self::assertSame(3, $singletonDecisions->decisionLevel(6));
        self::assertSame($singletonRule, $singletonDecisions->decisionRule(6));
    }

    public function testPackedGraphRestoresWatchesAndLinksWhenNodeMoveWatchMutatesBeforeThrowing(): void
    {
        $pool = $this->createPool(10);

        $callMoveWatch = \Closure::bind(static function (PackedRuleWatchGraph $g, int $from, int $to, RuleWatchNode $node): void {
            $g->moveWatch($from, $to, $node);
        }, null, PackedRuleWatchGraph::class);
        $hasWatchHeadKey = \Closure::bind(static function (PackedRuleWatchGraph $g, int $literal): bool {
            return \array_key_exists($literal, $g->watchHeads);
        }, null, PackedRuleWatchGraph::class);

        // 1) Direct moveWatch() restores both watch1 and watch2 (and links) when node mutates both and throws an \Error
        $moveGraph = new PackedRuleWatchGraph();
        $moveRule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $moveError = new \Error('Simulated moveWatch error');
        $moveThrowingNode = new class($moveRule, $moveError) extends RuleWatchNode {
            /** @var \Error */
            private $error;

            public function __construct(Rule $rule, \Error $error)
            {
                parent::__construct($rule);
                $this->error = $error;
            }

            public function moveWatch(int $from, int $to): void
            {
                parent::moveWatch($from, $to);
                $this->watch2 = 999;
                throw $this->error;
            }
        };
        $moveGraph->insert($moveThrowingNode);

        $caughtMoveError = null;
        try {
            $callMoveWatch($moveGraph, -1, 3, $moveThrowingNode);
        } catch (\Error $e) {
            $caughtMoveError = $e;
        }
        self::assertSame($moveError, $caughtMoveError);
        self::assertSame(-1, $moveThrowingNode->watch1);
        self::assertSame(2, $moveThrowingNode->watch2);
        self::assertTrue($hasWatchHeadKey($moveGraph, -1));
        self::assertFalse($hasWatchHeadKey($moveGraph, 3));

        $moveRecheck = new Decisions($pool);
        $moveRecheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 100));
        $moveRecheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 101));
        self::assertNull($moveGraph->propagateLiteral(1, 4, $moveRecheck));
        self::assertTrue($moveRecheck->satisfy(2));
        self::assertSame(4, $moveRecheck->decisionLevel(2));
        self::assertSame($moveRule, $moveRecheck->decisionRule(2));

        $moveWatch2Recheck = new Decisions($pool);
        $moveWatch2Recheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 105));
        $moveWatch2Recheck->decide(-2, 2, new GenericRule([-2], Rule::RULE_LEARNED, 106));
        self::assertNull($moveGraph->propagateLiteral(-2, 6, $moveWatch2Recheck));
        self::assertTrue($moveWatch2Recheck->satisfy(-1));
        self::assertSame(6, $moveWatch2Recheck->decisionLevel(-1));
        self::assertSame($moveRule, $moveWatch2Recheck->decisionRule(-1));

        // 2) propagateLiteral() restores both watch1 and watch2 (and links) when node mutates both and throws an \Error
        $propGraph = new PackedRuleWatchGraph();
        $propRule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 1);
        $propError = new \Error('Simulated propagate moveWatch error');
        $propThrowingNode = new class($propRule, $propError) extends RuleWatchNode {
            /** @var \Error */
            private $error;

            public function __construct(Rule $rule, \Error $error)
            {
                parent::__construct($rule);
                $this->error = $error;
            }

            public function moveWatch(int $from, int $to): void
            {
                parent::moveWatch($from, $to);
                $this->watch2 = 888;
                throw $this->error;
            }
        };
        $propGraph->insert($propThrowingNode);

        $propTrigger = new Decisions($pool);
        $propTrigger->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 102));
        $caughtPropError = null;
        try {
            $propGraph->propagateLiteral(1, 3, $propTrigger);
        } catch (\Error $e) {
            $caughtPropError = $e;
        }
        self::assertSame($propError, $caughtPropError);
        self::assertSame(-1, $propThrowingNode->watch1);
        self::assertSame(2, $propThrowingNode->watch2);
        self::assertTrue($hasWatchHeadKey($propGraph, -1));
        self::assertFalse($hasWatchHeadKey($propGraph, 3));

        $propRecheck = new Decisions($pool);
        $propRecheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 103));
        $propRecheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 104));
        self::assertNull($propGraph->propagateLiteral(1, 5, $propRecheck));
        self::assertTrue($propRecheck->satisfy(2));
        self::assertSame(5, $propRecheck->decisionLevel(2));
        self::assertSame($propRule, $propRecheck->decisionRule(2));

        $propWatch2Recheck = new Decisions($pool);
        $propWatch2Recheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 107));
        $propWatch2Recheck->decide(-2, 2, new GenericRule([-2], Rule::RULE_LEARNED, 108));
        self::assertNull($propGraph->propagateLiteral(-2, 7, $propWatch2Recheck));
        self::assertTrue($propWatch2Recheck->satisfy(-1));
        self::assertSame(7, $propWatch2Recheck->decisionLevel(-1));
        self::assertSame($propRule, $propWatch2Recheck->decisionRule(-1));
    }

    public function testPackedMoveWatchRejectsAbsentSourceWithoutMutatingNode(): void
    {
        $pool = $this->createPool(10);
        $graph = new PackedRuleWatchGraph();

        $presentRule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $presentNode = new RuleWatchNode($presentRule);
        $graph->insert($presentNode);

        $absentRule = new GenericRule([-4, 5, 6], Rule::RULE_LEARNED, 1);
        $absentNode = new RuleWatchNode($absentRule);

        $callMoveWatch = \Closure::bind(static function (PackedRuleWatchGraph $g, int $from, int $to, RuleWatchNode $node): void {
            $g->moveWatch($from, $to, $node);
        }, null, PackedRuleWatchGraph::class);
        $hasWatchHeadKey = \Closure::bind(static function (PackedRuleWatchGraph $g, int $literal): bool {
            return \array_key_exists($literal, $g->watchHeads);
        }, null, PackedRuleWatchGraph::class);

        // Absent source literal
        $thrown = false;
        try {
            $callMoveWatch($graph, -99, 3, $presentNode);
        } catch (\OutOfRangeException $e) {
            $thrown = true;
        }
        self::assertTrue($thrown);
        self::assertSame(-1, $presentNode->watch1);
        self::assertSame(2, $presentNode->watch2);
        self::assertFalse($hasWatchHeadKey($graph, 3));

        // Existing source literal that does not contain $absentNode
        $thrown = false;
        try {
            $callMoveWatch($graph, -1, 6, $absentNode);
        } catch (\OutOfRangeException $e) {
            $thrown = true;
        }
        self::assertTrue($thrown);
        self::assertSame(-4, $absentNode->watch1);
        self::assertSame(5, $absentNode->watch2);
        self::assertFalse($hasWatchHeadKey($graph, 6));

        // Existing node in -1 remains intact and still propagates
        $decisions = new Decisions($pool);
        $decisions->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 100));
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 101));
        self::assertNull($graph->propagateLiteral(1, 3, $decisions));
        self::assertTrue($decisions->satisfy(2));
        self::assertSame(3, $decisions->decisionLevel(2));
        self::assertSame($presentRule, $decisions->decisionRule(2));
    }

    public function testSubclassCanAccessProtectedWatchChainsOnSeparateRuleWatchGraphInstance(): void
    {
        $pool = $this->createPool(15);
        $otherGraph = new RuleWatchGraph();

        $insertedRule = new GenericRule([-1, 2], Rule::RULE_LEARNED, 0);
        $insertedNode = new RuleWatchNode($insertedRule);
        $otherGraph->insert($insertedNode);

        $accessor = new class extends RuleWatchGraph {
            public function countOtherChain(RuleWatchGraph $target, int $literal): int
            {
                return isset($target->watchChains[$literal]) ? \count($target->watchChains[$literal]) : 0;
            }

            public function seedOtherChain(RuleWatchGraph $target, int $literal, RuleWatchNode $node): void
            {
                if (!isset($target->watchChains[$literal])) {
                    $target->watchChains[$literal] = new RuleWatchChain;
                }
                $target->watchChains[$literal]->unshift($node);
            }
        };

        // Cross-instance protected $watchChains read sees nodes inserted on exact RuleWatchGraph
        self::assertSame(1, $accessor->countOtherChain($otherGraph, -1));

        // Cross-instance protected $watchChains seeding is seen by exact RuleWatchGraph::propagateLiteral()
        $seededRule = new GenericRule([-4, 5], Rule::RULE_LEARNED, 1);
        $accessor->seedOtherChain($otherGraph, -4, new RuleWatchNode($seededRule));

        $decisions = new Decisions($pool);
        $decisions->decide(4, 2, new GenericRule([4], Rule::RULE_LEARNED, 100));
        self::assertNull($otherGraph->propagateLiteral(4, 3, $decisions));
        self::assertTrue($decisions->satisfy(5));
        self::assertSame(3, $decisions->decisionLevel(5));
        self::assertSame($seededRule, $decisions->decisionRule(5));
    }

    public function testLegacyRuleWatchGraphSubclassMoveWatchOverrideIsInvokedDuringPropagateLiteral(): void
    {
        $pool = $this->createPool(15);
        $graph = new class extends RuleWatchGraph {
            /** @var list<array{0: int, 1: int, 2: RuleWatchNode}> */
            public $overrideCalls = [];

            protected function moveWatch(int $fromLiteral, int $toLiteral, RuleWatchNode $node): void
            {
                $this->overrideCalls[] = [$fromLiteral, $toLiteral, $node];
                parent::moveWatch($fromLiteral, $toLiteral, $node);
            }
        };

        $moveRule = new GenericRule([-1, 3, 10], Rule::RULE_LEARNED, 0);
        $unitRule = new GenericRule([-1, 11], Rule::RULE_LEARNED, 1);
        $moveNode = new RuleWatchNode($moveRule);
        $graph->insert($moveNode);
        $graph->insert(new RuleWatchNode($unitRule));

        $decisions = new Decisions($pool);
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($graph->propagateLiteral(1, 3, $decisions));

        self::assertSame([[-1, 10, $moveNode]], $graph->overrideCalls);
        self::assertSame(10, $moveNode->getOtherWatch(3));
        self::assertTrue($decisions->satisfy(11));
        self::assertSame(3, $decisions->decisionLevel(11));
        self::assertSame($unitRule, $decisions->decisionRule(11));

        // Destination reachability and source removal
        $destCheck = new Decisions($pool);
        $destCheck->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 101));
        $destCheck->decide(-10, 2, new GenericRule([-10], Rule::RULE_LEARNED, 102));
        self::assertNull($graph->propagateLiteral(-10, 4, $destCheck));
        self::assertTrue($destCheck->satisfy(3));
        self::assertSame(4, $destCheck->decisionLevel(3));
        self::assertSame($moveRule, $destCheck->decisionRule(3));

        $srcCheck = new Decisions($pool);
        $srcCheck->decide(-3, 1, new GenericRule([-3], Rule::RULE_LEARNED, 103));
        $srcCheck->decide(-10, 1, new GenericRule([-10], Rule::RULE_LEARNED, 104));
        $srcCheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 105));
        self::assertNull($graph->propagateLiteral(1, 4, $srcCheck));
        self::assertTrue($srcCheck->satisfy(11));
    }

    public function testSolverUsesBaseGraphByDefaultAndPackedSolverUsesPackedGraph(): void
    {
        $pkgA = new Package('vendor/a', '1.0.0.0', '1.0.0');
        $pkgB = new Package('vendor/b', '1.0.0.0', '1.0.0');
        $pkgC = new Package('vendor/c', '1.0.0.0', '1.0.0');
        $pkgA->setRequires([
            'vendor/b' => new Link('vendor/a', 'vendor/b', self::getVersionConstraint('==', '1.0.0.0'), Link::TYPE_REQUIRE, '1.0.0'),
        ]);
        $pool = new Pool([$pkgA, $pkgB, $pkgC]);

        $request = new Request();
        $request->requireName('vendor/a');

        $expectedOps = [
            [InstallOperation::class, 'vendor/b', '1.0.0.0'],
            [InstallOperation::class, 'vendor/a', '1.0.0.0'],
        ];
        $describeOps = static function (array $operations): array {
            $result = [];
            foreach ($operations as $operation) {
                self::assertInstanceOf(InstallOperation::class, $operation);
                $result[] = [\get_class($operation), $operation->getPackage()->getName(), $operation->getPackage()->getVersion()];
            }

            return $result;
        };

        // 1) Public `new Solver(...)` keeps chain-backed RuleWatchGraph so cross-instance Solver subclasses work
        $solver = new Solver(new DefaultPolicy(), $pool, new NullIO());
        $transaction = $solver->solve($request);
        $baseOps = $describeOps($transaction->getOperations());
        self::assertSame($expectedOps, $baseOps);

        $subSolver = new class(new DefaultPolicy(), $pool, new NullIO()) extends Solver {
            public function getOtherWatchGraph(Solver $target): RuleWatchGraph
            {
                return $target->watchGraph;
            }
        };
        $otherWatchGraph = $subSolver->getOtherWatchGraph($solver);
        self::assertSame(RuleWatchGraph::class, \get_class($otherWatchGraph));

        $chainAccessor = new class extends RuleWatchGraph {
            public function hasPopulatedWatchChains(RuleWatchGraph $target): bool
            {
                return \count($target->watchChains) > 0;
            }

            public function seedOtherChain(RuleWatchGraph $target, int $literal, RuleWatchNode $node): void
            {
                if (!isset($target->watchChains[$literal])) {
                    $target->watchChains[$literal] = new RuleWatchChain;
                }
                $target->watchChains[$literal]->unshift($node);
            }
        };
        self::assertTrue($chainAccessor->hasPopulatedWatchChains($otherWatchGraph));

        // Seeding protected $watchChains on the public Solver's graph propagates via RuleWatchGraph::propagateLiteral()
        $seededRule = new GenericRule([-1, 3], Rule::RULE_LEARNED, 99);
        $chainAccessor->seedOtherChain($otherWatchGraph, -1, new RuleWatchNode($seededRule));
        $seedDecisions = new Decisions($pool);
        $seedDecisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 100));
        self::assertNull($otherWatchGraph->propagateLiteral(1, 3, $seedDecisions));
        self::assertTrue($seedDecisions->satisfy(3));
        self::assertSame(3, $seedDecisions->decisionLevel(3));
        self::assertSame($seededRule, $seedDecisions->decisionRule(3));

        // 2) Internal PackedSolver uses PackedRuleWatchGraph on 64-bit PHP >= 8.2 (RuleWatchGraph otherwise) and solves identically
        $packedSolver = new PackedSolver(new DefaultPolicy(), $pool, new NullIO());
        $packedTransaction = $packedSolver->solve($request);
        self::assertSame($baseOps, $describeOps($packedTransaction->getOperations()));
        $expectedPackedGraphClass = (\PHP_VERSION_ID >= 80200 && \PHP_INT_SIZE >= 8) ? PackedRuleWatchGraph::class : RuleWatchGraph::class;
        self::assertSame($expectedPackedGraphClass, \get_class($subSolver->getOtherWatchGraph($packedSolver)));
    }

    public function testInstallerUsesPackedSolverAcrossUpdateDevExtractionAndLockedInstall(): void
    {
        $getWatchGraph = \Closure::bind(static function (Solver $s): RuleWatchGraph {
            return $s->watchGraph;
        }, null, Solver::class);

        $io = new class($getWatchGraph) extends NullIO {
            /** @var \Closure(Solver): RuleWatchGraph */
            private $getWatchGraph;

            /** @var list<array{0: string, 1: string, 2: string}> */
            public $recordedSolves = [];

            /**
             * @param \Closure(Solver): RuleWatchGraph $getWatchGraph
             */
            public function __construct(\Closure $getWatchGraph)
            {
                $this->getWatchGraph = $getWatchGraph;
            }

            public function writeError($messages, bool $newline = true, int $verbosity = IOInterface::NORMAL): void
            {
                if ($messages === 'Resolving dependencies through SAT') {
                    $trace = debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT, 4);
                    $solver = $trace[1]['object'] ?? null;
                    $caller = $trace[2]['function'] ?? 'unknown';
                    if ($solver instanceof Solver) {
                        $watchGraph = ($this->getWatchGraph)($solver);
                        $this->recordedSolves[] = [$caller, \get_class($solver), \get_class($watchGraph)];
                    }
                }
            }
        };

        $pkgA = new Package('vendor/a', '1.0.0.0', '1.0.0');
        $pkgB = new Package('vendor/b', '1.0.0.0', '1.0.0');
        $pkgDev = new Package('vendor/dev', '1.0.0.0', '1.0.0');
        $pkgA->setRequires([
            'vendor/b' => new Link('vendor/a', 'vendor/b', self::getVersionConstraint('==', '1.0.0.0'), Link::TYPE_REQUIRE, '1.0.0'),
        ]);

        $rootPackage = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $rootPackage->setRequires([
            'vendor/a' => new Link('root/app', 'vendor/a', self::getVersionConstraint('==', '1.0.0.0'), Link::TYPE_REQUIRE, '1.0.0'),
        ]);
        $rootPackage->setDevRequires([
            'vendor/dev' => new Link('root/app', 'vendor/dev', self::getVersionConstraint('==', '1.0.0.0'), Link::TYPE_DEV_REQUIRE, '1.0.0'),
        ]);

        $tempDir = self::getUniqueTmpDirectory();
        $vendorDir = $tempDir.'/vendor';

        try {
            $downloadManager = $this->getMockBuilder('Composer\Downloader\DownloadManager')
                ->setConstructorArgs([$io])
                ->getMock();
            $config = $this->getMockBuilder('Composer\Config')->getMock();
            $config->expects($this->any())
                ->method('get')
                ->will($this->returnCallback(static function ($key) use ($vendorDir) {
                    switch ($key) {
                        case 'vendor-dir':
                            return $vendorDir;
                        case 'lock':
                        case 'notify-on-install':
                            return true;
                        case 'platform':
                        case 'audit':
                            return [];
                        case 'policy':
                            return false;
                    }

                    throw new \UnexpectedValueException('Unknown key '.$key);
                }));

            $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock();
            $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
            $autoloadGenerator = $this->getMockBuilder('Composer\Autoload\AutoloadGenerator')->disableOriginalConstructor()->getMock();

            /** @var ?string $lockData */
            $lockData = null;
            $lockJsonMock = $this->getMockBuilder('Composer\Json\JsonFile')->disableOriginalConstructor()->getMock();
            $lockJsonMock->expects($this->any())
                ->method('read')
                ->will($this->returnCallback(static function () use (&$lockData) {
                    return json_decode((string) $lockData, true);
                }));
            $lockJsonMock->expects($this->any())
                ->method('exists')
                ->will($this->returnCallback(static function () use (&$lockData): bool {
                    return $lockData !== null;
                }));
            $lockJsonMock->expects($this->any())
                ->method('write')
                ->will($this->returnCallback(static function ($value, $options = 0) use (&$lockData): void {
                    $lockData = (string) json_encode($value, JSON_PRETTY_PRINT);
                }));

            $expectedWatchGraphClass = (\PHP_VERSION_ID >= 80200 && \PHP_INT_SIZE >= 8) ? PackedRuleWatchGraph::class : RuleWatchGraph::class;

            // Run 1: Update with require + require-dev invokes SAT solves in doUpdate() and extractDevPackages().
            // The subsequent doInstall(..., true) uses the resulting lock data and skips SAT verification.
            $repoManager1 = new RepositoryManager($io, $config, $httpDownloader, $eventDispatcher);
            $repoManager1->setLocalRepository(new InstalledArrayRepository());
            $repoManager1->addRepository(new ArrayRepository([$pkgA, $pkgB, $pkgDev]));
            $installManager1 = new InstallationManagerMock();
            $locker1 = new Locker($io, $lockJsonMock, $installManager1, '{}');

            $updateInstaller = new Installer($io, $config, clone $rootPackage, $downloadManager, $repoManager1, $locker1, $installManager1, $eventDispatcher, $autoloadGenerator);
            $updateInstaller->setUpdate(true);
            $updateInstaller->setDevMode(true);
            $updateInstaller->setWriteLock(true);
            $updateInstaller->setAuditConfig(new AuditConfig(false));
            self::assertSame(0, $updateInstaller->run());
            self::assertNotNull($lockData);

            self::assertSame([
                ['doUpdate', PackedSolver::class, $expectedWatchGraphClass],
                ['extractDevPackages', PackedSolver::class, $expectedWatchGraphClass],
            ], $io->recordedSolves);

            // Run 2: Standalone locked install invokes a SAT solve ONLY in doInstall()
            $io->recordedSolves = [];
            $repoManager2 = new RepositoryManager($io, $config, $httpDownloader, $eventDispatcher);
            $repoManager2->setLocalRepository(new InstalledArrayRepository());
            $installManager2 = new InstallationManagerMock();
            $locker2 = new Locker($io, $lockJsonMock, $installManager2, '{}');

            $lockedInstaller = new Installer($io, $config, clone $rootPackage, $downloadManager, $repoManager2, $locker2, $installManager2, $eventDispatcher, $autoloadGenerator);
            $lockedInstaller->setUpdate(false);
            $lockedInstaller->setDevMode(true);
            $lockedInstaller->setAuditConfig(new AuditConfig(false));
            self::assertSame(0, $lockedInstaller->run());

            self::assertSame([
                ['doInstall', PackedSolver::class, $expectedWatchGraphClass],
            ], $io->recordedSolves);
        } finally {
            self::removeTestDirectory($tempDir);
        }
    }

    public function testLargeChainAlternatingRetainedAndMovedPropagatesCorrectly(): void
    {
        $count = 2000;
        $pool = $this->createPool($count + 20);
        $graph = new PackedRuleWatchGraph();

        $retainedRules = [];
        $retainedNodes = [];
        $movedRules = [];
        $movedNodes = [];
        for ($i = 0; $i < $count; $i++) {
            $targetLiteral = $i + 10;
            if ($i % 2 === 0) {
                $rule = new GenericRule([-1, 2, $targetLiteral], Rule::RULE_LEARNED, $i);
                $node = new RuleWatchNode($rule);
                $graph->insert($node);
                $retainedRules[$targetLiteral] = $rule;
                $retainedNodes[$targetLiteral] = $node;
            } else {
                $rule = new GenericRule([-1, 3, $targetLiteral], Rule::RULE_LEARNED, $i);
                $node = new RuleWatchNode($rule);
                $graph->insert($node);
                $movedRules[$targetLiteral] = $rule;
                $movedNodes[$targetLiteral] = $node;
            }
        }

        $decisions = new Decisions($pool);
        $decisions->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 10000));
        $decisions->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 10001));

        self::assertNull($graph->propagateLiteral(1, 3, $decisions));

        // Retained nodes must still watch -1 and 2 immediately after the first pass
        foreach ($retainedNodes as $node) {
            self::assertSame(-1, $node->watch1);
            self::assertSame(2, $node->watch2);
        }

        foreach ($movedNodes as $targetLiteral => $node) {
            self::assertSame($targetLiteral, $node->getOtherWatch(3));
        }

        // Spot-check first-pass destination propagation on first, middle, and last moved nodes
        $sampleMovedTargets = [11, 1001, $count + 9];
        foreach ($sampleMovedTargets as $targetLiteral) {
            $check = new Decisions($pool);
            $check->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 10002));
            $check->decide(-$targetLiteral, 2, new GenericRule([-$targetLiteral], Rule::RULE_LEARNED, 10003));
            self::assertNull($graph->propagateLiteral(-$targetLiteral, 4, $check));
            self::assertTrue($check->satisfy(3));
            self::assertSame(4, $check->decisionLevel(3));
            self::assertSame($movedRules[$targetLiteral], $check->decisionRule(3));
        }

        // Re-propagating +1 without literal 2 satisfied moves all 1,000 previously retained nodes
        $recheck = new Decisions($pool);
        $recheck->decide(-2, 1, new GenericRule([-2], Rule::RULE_LEARNED, 10004));
        $recheck->decide(1, 2, new GenericRule([1], Rule::RULE_LEARNED, 10005));
        self::assertNull($graph->propagateLiteral(1, 5, $recheck));
        self::assertTrue($recheck->undecided(3));

        foreach ($retainedNodes as $targetLiteral => $node) {
            self::assertSame($targetLiteral, $node->getOtherWatch(2));
        }

        // Replay second-pass destination literals to verify destination links were not dropped
        $sampleRetainedTargets = [10, 1000, $count + 8];
        foreach ($sampleRetainedTargets as $targetLiteral) {
            $destCheck = new Decisions($pool);
            $destCheck->decide(1, 1, new GenericRule([1], Rule::RULE_LEARNED, 10006));
            $destCheck->decide(-$targetLiteral, 2, new GenericRule([-$targetLiteral], Rule::RULE_LEARNED, 10007));
            self::assertNull($graph->propagateLiteral(-$targetLiteral, 6, $destCheck));
            self::assertTrue($destCheck->satisfy(2));
            self::assertSame(6, $destCheck->decisionLevel(2));
            self::assertSame($retainedRules[$targetLiteral], $destCheck->decisionRule(2));
        }
    }

    /**
     * @return array<string, array{callable(): RuleWatchGraph}>
     */
    public static function provideGraphFactories(): array
    {
        return [
            'RuleWatchGraph' => [static function (): RuleWatchGraph {
                return new RuleWatchGraph();
            }],
            'PackedRuleWatchGraph' => [static function (): RuleWatchGraph {
                return new PackedRuleWatchGraph();
            }],
        ];
    }

    private function requireZendMemoryAccounting(): void
    {
        if (\getenv('USE_ZEND_ALLOC') === '0' || \memory_get_usage() === 0) { // @phpstan-ignore identical.alwaysFalse (USE_ZEND_ALLOC=0 returns 0 despite positive-int stub)
            $this->markTestSkipped('Zend memory accounting is disabled (USE_ZEND_ALLOC=0)');
        }
    }

    private function createPool(int $packageCount): Pool
    {
        $packages = [];
        for ($i = 1; $i <= $packageCount; $i++) {
            $packages[] = new Package('pkg/p'.$i, '1.0.0.0', '1.0.0');
        }

        return new Pool($packages);
    }
}
