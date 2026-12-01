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
use Composer\Factory;
use Composer\Installer;
use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Package\Link;
use Composer\Package\Package;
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

        $decisions = $this->createDecisions($pool, [2 => 1, 1 => 2]);

        self::assertNull($graph->propagateLiteral(1, 3, $decisions));

        // Unit rule decided +14 at level 3 with exact reason rule; disabled, satisfied, and moved rules made no decisions
        self::assertDecision($decisions, 14, 3, $unitRule);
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
            $checkDecisions = $this->createDecisions($pool, [1 => 1, -$movedLiteral => 2]);
            self::assertNull($graph->propagateLiteral(-$movedLiteral, 4, $checkDecisions));
            self::assertTrue($checkDecisions->satisfy(3), 'Moved rule should propagate +3 when -'.$movedLiteral.' is decided');
            self::assertSame(4, $checkDecisions->decisionLevel(3));
            self::assertSame($expectedRule, $checkDecisions->decisionRule(3));
        }

        // Re-enabling disabledRule and propagating +1 on fresh decisions exercises all retained nodes
        // while proving moved nodes were actually removed from -1 (no conflict even with -3, -10, -12, -15 decided)
        $disabledRule->enable();
        $recheck = $this->createDecisions($pool, [-3 => 1, -10 => 1, -12 => 1, -15 => 1, 1 => 2]);

        self::assertPropagates($graph, 1, 5, $recheck, [11 => $disabledRule, 14 => $unitRule]);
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

        $decisions = $this->createDecisions($pool, [1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 3, $decisions));
        self::assertSame(-2, $node->watch1);
        self::assertSame(3, $node->watch2);

        // Verify propagation from the moved watch2 literal (3) decides -2 with level and reason
        $check = $this->createDecisions($pool, [1 => 1, -3 => 2]);
        self::assertPropagates($graph, -3, 4, $check, [-2 => $rule]);

        // Verify source literal -1 no longer holds a stale entry for $rule
        $staleCheck = $this->createDecisions($pool, [2 => 1, -3 => 1, 1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 2, $staleCheck));
    }

    /**
     * @dataProvider provideGraphClasses
     * @param class-string<RuleWatchGraph> $graphClass
     */
    public function testPropagateLiteralSelectsAlreadySatisfiedAlternativePastFalsifiedAlternative(string $graphClass): void
    {
        $pool = $this->createPool(10);
        $graph = new $graphClass();

        // Initially watches -1 and 2; literal 3 will be falsified while literal 4 is already satisfied
        $rule = new GenericRule([-1, 2, 3, 4], Rule::RULE_LEARNED, 0);
        $node = new RuleWatchNode($rule);
        $graph->insert($node);

        $decisions = $this->createDecisions($pool, [-3 => 1, 4 => 1, 1 => 2]);

        self::assertNull($graph->propagateLiteral(1, 2, $decisions));
        self::assertTrue($decisions->undecided(2));
        self::assertSame(4, $node->watch1);
        self::assertSame(2, $node->watch2);

        // Verify rule moved onto literal 4 and propagates +2 when -4 is decided alongside +1 and -3
        $check = $this->createDecisions($pool, [1 => 1, -3 => 1, -4 => 2]);
        self::assertPropagates($graph, -4, 5, $check, [2 => $rule]);

        // Verify source literal -1 no longer holds a stale entry
        $staleCheck = $this->createDecisions($pool, [-2 => 1, -3 => 1, -4 => 1, 1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 2, $staleCheck));
    }

    /**
     * @dataProvider provideGraphClasses
     * @param class-string<RuleWatchGraph> $graphClass
     */
    public function testBothWatchesStartingOnSameLiteralViaWatch2OnHighestMoveToDistinctLiterals(string $graphClass): void
    {
        $pool = $this->createPool(10);
        $graph = new $graphClass();

        $rule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $node = new RuleWatchNode($rule);

        // Decide -1 at a higher level than 2 so watch2OnHighest places watch2 on -1 too
        $setup = $this->createDecisions($pool, [2 => 1, -1 => 3]);
        $node->watch2OnHighest($setup);
        self::assertSame(-1, $node->watch1);
        self::assertSame(-1, $node->watch2);

        $graph->insert($node);

        $decisions = $this->createDecisions($pool, [1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 2, $decisions));
        self::assertSame(2, $node->watch1);
        self::assertSame(3, $node->watch2);

        // Propagation from -2 decides +3
        $checkFrom2 = $this->createDecisions($pool, [1 => 1, -2 => 2]);
        self::assertPropagates($graph, -2, 4, $checkFrom2, [3 => $rule]);

        // Propagation from -3 decides +2
        $checkFrom3 = $this->createDecisions($pool, [1 => 1, -3 => 2]);
        self::assertPropagates($graph, -3, 5, $checkFrom3, [2 => $rule]);

        // Source literal -1 no longer holds either watch slot
        $staleCheck = $this->createDecisions($pool, [-2 => 1, -3 => 1, 1 => 2]);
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

        $decisions = $this->createDecisions($pool, [1 => 1]);
        self::assertPropagates($graph, 1, 2, $decisions, [11 => $retainedRule]);

        // Move [-20, -19, -1] from -20 onto -1 by deciding +20
        $moveBackDecisions = $this->createDecisions($pool, [20 => 1]);
        self::assertNull($graph->propagateLiteral(20, 2, $moveBackDecisions));
        self::assertSame(-1, $moveIntoNode->getOtherWatch(-19));

        // Also insert a new learned rule watching -1
        $newRule = new GenericRule([-1, 14], Rule::RULE_LEARNED, 4);
        $graph->insert(new RuleWatchNode($newRule));

        // Propagating +1 on fresh decisions with +20 decided (and moved rules falsified) must reach all active rules without conflict
        $recheck = $this->createDecisions($pool, [-3 => 1, -10 => 1, -12 => 1, 20 => 1, 1 => 2]);
        self::assertPropagates($graph, 1, 3, $recheck, [11 => $retainedRule, -19 => $moveIntoRule, 14 => $newRule]);

        // Emptying a single-element watch list completely and re-inserting into it also works
        // Falsifying 3 and 10 ensures a stale source entry for [-1, 3, 10] would fail with a conflict
        $emptyGraph = new PackedRuleWatchGraph();
        $emptyGraph->insert(new RuleWatchNode(new GenericRule([-1, 3, 10], Rule::RULE_LEARNED, 10)));

        $d1 = $this->createDecisions($pool, [1 => 1]);
        self::assertNull($emptyGraph->propagateLiteral(1, 1, $d1));

        $reinsertedRule = new GenericRule([-1, 15], Rule::RULE_LEARNED, 11);
        $emptyGraph->insert(new RuleWatchNode($reinsertedRule));
        $d2 = $this->createDecisions($pool, [-3 => 1, -10 => 1, 1 => 2]);
        self::assertPropagates($emptyGraph, 1, 4, $d2, [15 => $reinsertedRule]);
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

        $decisions = $this->createDecisions($pool, [-11 => 1, 1 => 2]);

        self::assertSame($conflictingRule, $graph->propagateLiteral(1, 2, $decisions));
        self::assertTrue($decisions->undecided(10));

        // After backtracking to fresh decisions:
        // 1) Moved node propagates from its new watch literal 12
        $movedCheck = $this->createDecisions($pool, [1 => 1, -12 => 2]);
        self::assertPropagates($graph, -12, 3, $movedCheck, [3 => $movedBeforeConflictRule]);

        // 2) Both conflicting and unvisited nodes remain on -1, and falsifying 3 & 12 proves moved node was removed
        $retainedCheck = $this->createDecisions($pool, [-3 => 1, -12 => 1, 1 => 2]);
        self::assertPropagates($graph, 1, 4, $retainedCheck, [10 => $unvisitedRule, 11 => $conflictingRule]);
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

        $decisions = $this->createDecisions($pool, [1 => 2]);
        self::assertPropagates($graph, 1, 4, $decisions, [-2 => $multiRule, -3 => $multiRule]);

        // MultiConflictRule remains intact on -1, decides -3 before hitting conflict on -2, and returns conflict
        $conflictDecisions = $this->createDecisions($pool, [2 => 1, 1 => 2]);
        self::assertSame($multiRule, $graph->propagateLiteral(1, 2, $conflictDecisions));
        self::assertDecision($conflictDecisions, -3, 2, $multiRule);

        // MultiConflictRule watches -2 and skips already-satisfied -3 without overwriting its earlier metadata
        $earlierRule = new GenericRule([-3], Rule::RULE_LEARNED, 99);
        $secondLitDecisions = new Decisions($pool);
        $secondLitDecisions->decide(-3, 1, $earlierRule);
        $secondLitDecisions->decide(2, 2, new GenericRule([2], Rule::RULE_LEARNED, 103));
        self::assertPropagates($graph, 2, 3, $secondLitDecisions, [-1 => $multiRule]);
        self::assertDecision($secondLitDecisions, -3, 1, $earlierRule);

        // MultiConflictRule watches -3
        $thirdLitDecisions = $this->createDecisions($pool, [3 => 2]);
        self::assertPropagates($graph, 3, 5, $thirdLitDecisions, [-1 => $multiRule, -2 => $multiRule]);

        // Both GenericRules surrounding MultiConflictRule moved cleanly to their new watches
        $expectedMovedRules = [
            10 => $moveBeforeRule,
            11 => $moveAfterRule,
        ];
        foreach ($expectedMovedRules as $movedLiteral => $expectedRule) {
            $movedDecisions = $this->createDecisions($pool, [1 => 1, -$movedLiteral => 2]);
            self::assertPropagates($graph, -$movedLiteral, 6, $movedDecisions, [4 => $expectedRule]);
        }
    }

    public function testAssertionsAreIgnoredAndUnwatchedLiteralsReturnNull(): void
    {
        $pool = $this->createPool(5);
        $graph = new PackedRuleWatchGraph();

        $graph->insert(new RuleWatchNode(new GenericRule([-1], Rule::RULE_LEARNED, 0)));

        $decisions = $this->createDecisions($pool, [1 => 1]);
        self::assertNull($graph->propagateLiteral(1, 1, $decisions));
        self::assertCount(1, $decisions);

        $decisions->decide(2, 1, new GenericRule([2], Rule::RULE_LEARNED, 101));
        self::assertNull($graph->propagateLiteral(2, 1, $decisions));
        self::assertCount(2, $decisions);
    }

    /**
     * @dataProvider provideGraphClasses
     * @param class-string<RuleWatchGraph> $graphClass
     */
    public function testConflictPriorityPreservesNewestFirstOrderAfterMoves(string $graphClass): void
    {
        $pool = $this->createPool(15);
        $graph = new $graphClass();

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
        $firstPass = $this->createDecisions($pool, [2 => 1, 5 => 1, 1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 2, $firstPass));

        // Replay with both +2 and +5 falsified must still hit newer [-1, 5] before older [-1, 2]
        $replay = $this->createDecisions($pool, [-2 => 1, -5 => 1, 1 => 2]);
        self::assertSame($newerConflictRule, $graph->propagateLiteral(1, 2, $replay));

        // Destination literal 4 must have the moved rule [-1, 3, 4] prepended ahead of older [4, 8]
        $destReplay = $this->createDecisions($pool, [1 => 1, -3 => 1, -8 => 1, -4 => 2]);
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
        $decisions = $this->createDecisions($pool, [1 => 1]);
        $warmGraph = new PackedRuleWatchGraph();
        $warmGraph->insert(new RuleWatchNode($drainRules[0]));
        unset($warmGraph);

        gc_collect_cycles();
        $baseMem = memory_get_usage();
        $drainedGraph = self::packedGraphWithRules($drainRules);
        $conflict = $drainedGraph->propagateLiteral(1, 1, $decisions);
        gc_collect_cycles();
        $drainedMem = memory_get_usage() - $baseMem;

        self::assertNull($conflict);
        unset($decisions);
        self::assertWatchHeadLiterals($drainedGraph, [2, 3]);

        // Re-inserting into the drained literal propagates cleanly with zero stale entries
        $newRule = new GenericRule([-1, 5], Rule::RULE_LEARNED, 100001);
        $drainedGraph->insert(new RuleWatchNode($newRule));
        $recheck = $this->createDecisions($pool, [-2 => 1, -3 => 1, 1 => 2]);
        self::assertPropagates($drainedGraph, 1, 3, $recheck, [5 => $newRule]);

        unset($drainedGraph, $recheck);
        $this->requireZendMemoryAccounting();

        // Compare against a fresh PackedRuleWatchGraph populated directly with the same 65,536 rules (131,072 live watch slots)
        gc_collect_cycles();
        $freshBaseMem = memory_get_usage();
        $freshGraph = self::packedGraphWithRules($liveRules);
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

        $drainedGraph = self::packedGraphWithRules($drainRules);
        $decisions = new Decisions($pool);
        for ($i = 0; $i < $bucketCount; $i++) {
            $lit = $i + 10;
            $decisions->decide($lit, 1, new GenericRule([$lit], Rule::RULE_LEARNED, 100000 + $i));
            self::assertNull($drainedGraph->propagateLiteral($lit, 1, $decisions));
        }
        unset($decisions);

        self::assertWatchHeadLiterals($drainedGraph, [2, 3, 4, 5]);

        // Surviving multi-node chain on literal 2 must still propagate both distinct rules after compaction
        $survivingDecisions = $this->createDecisions($pool, [3 => 1, -2 => 2]);
        self::assertPropagates($drainedGraph, -2, 4, $survivingDecisions, [4 => $survivingRuleA, 5 => $survivingRuleB]);
        unset($survivingDecisions);
        $this->requireZendMemoryAccounting();

        // Measure exact retained memory owned by $drainedGraph vs an equivalent fresh PackedRuleWatchGraph
        gc_collect_cycles();
        $beforeUnsetDrained = memory_get_usage();
        unset($drainedGraph);
        gc_collect_cycles();
        $drainedFreed = $beforeUnsetDrained - memory_get_usage();

        $freshGraph = self::packedGraphWithRules($liveRules);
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
        $boundaryDecisions = $this->createDecisions($pool, [5001 => 2]);
        self::assertPropagates($packedGraph, 5001, 3, $boundaryDecisions, [5002 => $boundaryRule]);

        $boundaryDecisionsSecondWatch = $this->createDecisions($pool, [-5002 => 2]);
        self::assertPropagates($packedGraph, -5002, 4, $boundaryDecisionsSecondWatch, [-5001 => $boundaryRule]);

        $this->requireZendMemoryAccounting();

        // Crossing 65,536 -> 65,538 slots allocates a small new chunk instead of doubling a 65,536-entry flat array (>2 MB)
        self::assertLessThan(262144, $afterBoundary - $beforeBoundary);
        if ($canResetPeak) {
            self::assertLessThan(262144, $peakAfterBoundary - $beforeBoundary);
        }
    }

    /**
     * @dataProvider provideGraphClasses
     * @param class-string<RuleWatchGraph> $graphClass
     */
    public function testSameLiteralMoveWatchMovesNonHeadNodeToHeadAndPreservesSuccessorsOnBothGraphs(string $graphClass): void
    {
        $pool = $this->createPool(15);
        $graph = new $graphClass();
        $olderRule = new GenericRule([-7, 8], Rule::RULE_LEARNED, 0);
        $newerRule = new GenericRule([-7, 9], Rule::RULE_LEARNED, 1);
        $olderNode = new RuleWatchNode($olderRule);
        $graph->insert($olderNode);
        $graph->insert(new RuleWatchNode($newerRule));

        // First move the older node past its predecessor, then move it again from the head.
        foreach ([1 => 3, 0 => 4] as $offset => $level) {
            self::moveWatch($graph, -7, -7, $olderNode, $offset);
            self::assertSame([-7, 8], [$olderNode->watch1, $olderNode->watch2]);

            $conflict = $this->createDecisions($pool, [-8 => 1, -9 => 1, 7 => 2]);
            self::assertSame($olderRule, $graph->propagateLiteral(7, 2, $conflict));

            $decisions = $this->createDecisions($pool, [7 => 2]);
            self::assertPropagates($graph, 7, $level, $decisions, [8 => $olderRule, 9 => $newerRule]);
        }

        $singletonRule = new GenericRule([-5, 6], Rule::RULE_LEARNED, 2);
        $singletonNode = new RuleWatchNode($singletonRule);
        $graph->insert($singletonNode);
        self::moveWatch($graph, -5, -5, $singletonNode);

        $decisions = $this->createDecisions($pool, [5 => 2]);
        self::assertPropagates($graph, 5, 3, $decisions, [6 => $singletonRule]);
    }

    /**
     * @dataProvider provideWatchMovePaths
     */
    public function testPackedGraphRestoresWatchesAndLinksWhenNodeMoveWatchMutatesBeforeThrowing(bool $propagate): void
    {
        $pool = $this->createPool(10);
        $graph = new PackedRuleWatchGraph();
        $rule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $node = new class($rule) extends RuleWatchNode {
            /** @var \Error */
            public $error;

            public function moveWatch(int $from, int $to): void
            {
                parent::moveWatch($from, $to);
                $this->watch2 = 999;
                throw $this->error;
            }
        };
        $error = new \Error('Simulated moveWatch error');
        $node->error = $error;
        $graph->insert($node);

        try {
            if ($propagate) {
                $graph->propagateLiteral(1, 3, $this->createDecisions($pool, [1 => 2]));
            } else {
                self::moveWatch($graph, -1, 3, $node);
            }
            self::fail('Expected the watch move to throw');
        } catch (\Error $e) {
            self::assertSame($error, $e);
        }
        self::assertSame([-1, 2], [$node->watch1, $node->watch2]);
        self::assertWatchHeadLiterals($graph, [-1, 2]);

        $firstWatch = $this->createDecisions($pool, [-3 => 1, 1 => 2]);
        self::assertPropagates($graph, 1, 4, $firstWatch, [2 => $rule]);

        $secondWatch = $this->createDecisions($pool, [-3 => 1, -2 => 2]);
        self::assertPropagates($graph, -2, 6, $secondWatch, [-1 => $rule]);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideWatchMovePaths(): array
    {
        return ['propagateLiteral' => [true], 'moveWatch' => [false]];
    }

    public function testPackedMoveWatchRejectsAbsentSourceWithoutMutatingNode(): void
    {
        $pool = $this->createPool(10);
        $graph = new PackedRuleWatchGraph();
        $presentRule = new GenericRule([-1, 2, 3], Rule::RULE_LEARNED, 0);
        $presentNode = new RuleWatchNode($presentRule);
        $absentNode = new RuleWatchNode(new GenericRule([-4, 5, 6], Rule::RULE_LEARNED, 1));
        $graph->insert($presentNode);

        foreach ([[-99, 3, $presentNode, [-1, 2]], [-1, 6, $absentNode, [-4, 5]]] as [$from, $to, $node, $expectedWatches]) {
            try {
                self::moveWatch($graph, $from, $to, $node);
                self::fail('Expected moveWatch to reject the absent source at '.$from);
            } catch (\OutOfRangeException $e) {
                self::assertSame($expectedWatches, [$node->watch1, $node->watch2]);
                self::assertWatchHeadLiterals($graph, [-1, 2]);
            }
        }

        $decisions = $this->createDecisions($pool, [-3 => 1, 1 => 2]);
        self::assertPropagates($graph, 1, 3, $decisions, [2 => $presentRule]);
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

        $decisions = $this->createDecisions($pool, [4 => 2]);
        self::assertPropagates($otherGraph, 4, 3, $decisions, [5 => $seededRule]);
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

        $decisions = $this->createDecisions($pool, [1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 3, $decisions));

        self::assertSame([[-1, 10, $moveNode]], $graph->overrideCalls);
        self::assertSame(10, $moveNode->getOtherWatch(3));
        self::assertDecision($decisions, 11, 3, $unitRule);

        // Destination reachability and source removal
        $destCheck = $this->createDecisions($pool, [1 => 1, -10 => 2]);
        self::assertPropagates($graph, -10, 4, $destCheck, [3 => $moveRule]);

        $srcCheck = $this->createDecisions($pool, [-3 => 1, -10 => 1, 1 => 2]);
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
        $seedDecisions = $this->createDecisions($pool, [1 => 2]);
        self::assertPropagates($otherWatchGraph, 1, 3, $seedDecisions, [3 => $seededRule]);

        // 2) Internal PackedSolver uses PackedRuleWatchGraph on 64-bit PHP >= 8.2 (RuleWatchGraph otherwise) and solves identically
        $packedSolver = new PackedSolver(new DefaultPolicy(), $pool, new NullIO());
        $packedTransaction = $packedSolver->solve($request);
        self::assertSame($baseOps, $describeOps($packedTransaction->getOperations()));
        $expectedPackedGraphClass = (\PHP_VERSION_ID >= 80200 && \PHP_INT_SIZE >= 8) ? PackedRuleWatchGraph::class : RuleWatchGraph::class;
        self::assertSame($expectedPackedGraphClass, \get_class($subSolver->getOtherWatchGraph($packedSolver)));
    }

    public function testInstallerUsesPackedSolverAcrossUpdateDevExtractionAndLockedInstall(): void
    {
        $io = new class extends NullIO {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public $recordedSolves = [];

            public function writeError($messages, bool $newline = true, int $verbosity = IOInterface::NORMAL): void
            {
                if ($messages !== 'Resolving dependencies through SAT') {
                    return;
                }

                $trace = debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                $solver = $trace[1]['object'] ?? null;
                if ($solver instanceof Solver) {
                    $getGraph = \Closure::bind(static function (Solver $solver): RuleWatchGraph {
                        return $solver->watchGraph;
                    }, null, Solver::class);
                    $this->recordedSolves[] = [$trace[2]['function'], \get_class($solver), \get_class($getGraph($solver))];
                }
            }
        };

        $this->initTempComposer([
            'name' => 'root/app',
            'require' => ['vendor/a' => '1.0'],
            'require-dev' => ['vendor/dev' => '1.0'],
            'repositories' => [['type' => 'package', 'package' => [
                ['name' => 'vendor/a', 'version' => '1.0', 'type' => 'metapackage'],
                ['name' => 'vendor/dev', 'version' => '1.0', 'type' => 'metapackage'],
            ]]],
        ]);

        $expectedGraph = (\PHP_VERSION_ID >= 80200 && \PHP_INT_SIZE >= 8) ? PackedRuleWatchGraph::class : RuleWatchGraph::class;
        $expectedSolves = [
            'update' => [
                ['doUpdate', PackedSolver::class, $expectedGraph],
                ['extractDevPackages', PackedSolver::class, $expectedGraph],
            ],
            'install' => [
                ['doInstall', PackedSolver::class, $expectedGraph],
            ],
        ];

        foreach ($expectedSolves as $command => $expected) {
            $io->recordedSolves = [];
            $composer = Factory::create($io, null, true, true);
            $installer = Installer::create($io, $composer);
            $installer->setUpdate($command === 'update')->setDevMode(true)->setAuditConfig(new AuditConfig(false));

            self::assertSame(0, $installer->run());
            self::assertFileExists('composer.lock');
            self::assertSame($expected, $io->recordedSolves);
        }
    }

    public function testLargeChainAlternatingRetainedAndMovedPropagatesCorrectly(): void
    {
        $count = 2000;
        $pool = $this->createPool($count + 20);
        $graph = new PackedRuleWatchGraph();

        $rules = [];
        $retainedNodes = [];
        $movedNodes = [];
        for ($i = 0; $i < $count; $i++) {
            $targetLiteral = $i + 10;
            $otherWatch = $i % 2 === 0 ? 2 : 3;
            $rules[$targetLiteral] = new GenericRule([-1, $otherWatch, $targetLiteral], Rule::RULE_LEARNED, $i);
            $node = new RuleWatchNode($rules[$targetLiteral]);
            $graph->insert($node);
            if ($otherWatch === 2) {
                $retainedNodes[$targetLiteral] = $node;
            } else {
                $movedNodes[$targetLiteral] = $node;
            }
        }

        $decisions = $this->createDecisions($pool, [2 => 1, 1 => 2]);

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
            $check = $this->createDecisions($pool, [1 => 1, -$targetLiteral => 2]);
            self::assertPropagates($graph, -$targetLiteral, 4, $check, [3 => $rules[$targetLiteral]]);
        }

        // Re-propagating +1 without literal 2 satisfied moves all 1,000 previously retained nodes
        $recheck = $this->createDecisions($pool, [-2 => 1, 1 => 2]);
        self::assertNull($graph->propagateLiteral(1, 5, $recheck));
        self::assertTrue($recheck->undecided(3));

        foreach ($retainedNodes as $targetLiteral => $node) {
            self::assertSame($targetLiteral, $node->getOtherWatch(2));
        }

        // Replay second-pass destination literals to verify destination links were not dropped
        $sampleRetainedTargets = [10, 1000, $count + 8];
        foreach ($sampleRetainedTargets as $targetLiteral) {
            $destCheck = $this->createDecisions($pool, [1 => 1, -$targetLiteral => 2]);
            self::assertPropagates($graph, -$targetLiteral, 6, $destCheck, [2 => $rules[$targetLiteral]]);
        }
    }

    /**
     * @return array<string, array{class-string<RuleWatchGraph>}>
     */
    public static function provideGraphClasses(): array
    {
        return ['legacy' => [RuleWatchGraph::class], 'packed' => [PackedRuleWatchGraph::class]];
    }

    /**
     * @param array<int, Rule> $expectedRules
     */
    private static function assertPropagates(RuleWatchGraph $graph, int $literal, int $level, Decisions $decisions, array $expectedRules): void
    {
        self::assertNull($graph->propagateLiteral($literal, $level, $decisions));
        foreach ($expectedRules as $decidedLiteral => $rule) {
            self::assertDecision($decisions, $decidedLiteral, $level, $rule);
        }
    }

    private static function assertDecision(Decisions $decisions, int $literal, int $level, Rule $rule): void
    {
        self::assertTrue($decisions->satisfy($literal), 'Expected a decision satisfying '.$literal);
        self::assertSame($level, $decisions->decisionLevel($literal), 'Decision level for '.$literal);
        self::assertSame($rule, $decisions->decisionRule($literal), 'Decision reason for '.$literal);
    }

    /**
     * @param list<int> $expected
     */
    private static function assertWatchHeadLiterals(PackedRuleWatchGraph $graph, array $expected): void
    {
        $literals = \Closure::bind(static function (PackedRuleWatchGraph $graph): array {
            return array_keys($graph->watchHeads);
        }, null, PackedRuleWatchGraph::class);
        $actual = $literals($graph);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    private static function moveWatch(RuleWatchGraph $graph, int $from, int $to, RuleWatchNode $node, int $offset = 0): void
    {
        $move = \Closure::bind(static function () use ($graph, $from, $to, $node, $offset): void {
            if (!$graph instanceof PackedRuleWatchGraph) {
                $graph->watchChains[$from]->seek($offset);
            }
            $graph->moveWatch($from, $to, $node);
        }, null, RuleWatchGraph::class);
        $move();
    }

    /**
     * @param Rule[] $rules
     */
    private static function packedGraphWithRules(array $rules): PackedRuleWatchGraph
    {
        $graph = new PackedRuleWatchGraph();
        foreach ($rules as $rule) {
            $graph->insert(new RuleWatchNode($rule));
        }

        return $graph;
    }

    private function requireZendMemoryAccounting(): void
    {
        if (\getenv('USE_ZEND_ALLOC') === '0' || \memory_get_usage() === 0) { // @phpstan-ignore identical.alwaysFalse (USE_ZEND_ALLOC=0 returns 0 despite positive-int stub)
            $this->markTestSkipped('Zend memory accounting is disabled (USE_ZEND_ALLOC=0)');
        }
    }

    /**
     * @param array<int, int> $levelsByLiteral
     */
    private function createDecisions(Pool $pool, array $levelsByLiteral): Decisions
    {
        $decisions = new Decisions($pool);
        foreach ($levelsByLiteral as $literal => $level) {
            $decisions->decide($literal, $level, new GenericRule([$literal], Rule::RULE_LEARNED, 0));
        }

        return $decisions;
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
