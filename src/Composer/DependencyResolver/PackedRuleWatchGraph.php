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

namespace Composer\DependencyResolver;

/**
 * Packed intrusive singly-linked list implementation of RuleWatchGraph
 *
 * Avoids SplDoublyLinkedList's O(n) offsetUnset() traversal on watch moves
 * while preserving newest-first traversal and conflict priority order.
 *
 * @internal
 */
final class PackedRuleWatchGraph extends RuleWatchGraph
{
    private const CHUNK_SHIFT = 12;
    private const CHUNK_MASK = 4095;

    /** @var array<int, int> */
    private $watchHeads = [];

    /** @var int */
    private $watchHeadsPeakCount = 0;

    /** @var array<int, array<int, RuleWatchNode>> One node entry for each pair of adjacent link slots. */
    private $slotNodes = [];

    /** @var array<int, array<int, int>> */
    private $slotNext = [];

    /** @var int */
    private $nextPair = 0;

    public function insert(RuleWatchNode $node): void
    {
        $rule = $node->getRule();
        if ($rule->isAssertion()) {
            return;
        }

        if ($rule instanceof MultiConflictRule) {
            $literals = $rule->getLiterals();
            $slot = $this->nextPair << 1;
            $this->nextPair += (\count($literals) + 1) >> 1;
            foreach ($literals as $literal) {
                $chunk = $slot >> self::CHUNK_SHIFT;
                $offset = $slot & self::CHUNK_MASK;
                if (($offset & 1) === 0) {
                    $this->slotNodes[$chunk][$offset >> 1] = $node;
                }
                $this->slotNext[$chunk][$offset] = $this->watchHeads[$literal] ?? -1;
                $this->watchHeads[$literal] = $slot++;
            }

            return;
        }

        $slot = $this->nextPair++ << 1;
        $chunk = $slot >> self::CHUNK_SHIFT;
        $offset = $slot & self::CHUNK_MASK;
        $this->slotNodes[$chunk][$offset >> 1] = $node;
        $this->slotNext[$chunk][$offset] = $this->watchHeads[$node->watch1] ?? -1;
        $this->watchHeads[$node->watch1] = $slot;
        $this->slotNext[$chunk][$offset + 1] = $this->watchHeads[$node->watch2] ?? -1;
        $this->watchHeads[$node->watch2] = $slot + 1;
    }

    public function propagateLiteral(int $decidedLiteral, int $level, Decisions $decisions): ?Rule
    {
        $literal = -$decidedLiteral;

        $prevSlot = -1;
        $slotNodes = $this->slotNodes;
        for ($slot = $this->watchHeads[$literal] ?? -1; $slot !== -1; $slot = $nextSlot) {
            $chunk = $slot >> self::CHUNK_SHIFT;
            $offset = $slot & self::CHUNK_MASK;
            $nextSlot = $this->slotNext[$chunk][$offset];
            $node = $slotNodes[$chunk][$offset >> 1];
            $rule = $node->getRule();

            if (!$rule instanceof MultiConflictRule) {
                $otherWatch = $node->getOtherWatch($literal);

                if (!$rule->isDisabled() && !$decisions->satisfy($otherWatch)) {
                    foreach ($rule->getLiterals() as $ruleLiteral) {
                        if ($ruleLiteral !== $literal && $ruleLiteral !== $otherWatch && !$decisions->conflict($ruleLiteral)) {
                            $this->moveSlot($literal, $ruleLiteral, $node, $slot, $prevSlot, $nextSlot);
                            continue 2;
                        }
                    }

                    if ($decisions->conflict($otherWatch)) {
                        return $rule;
                    }

                    $decisions->decide($otherWatch, $level, $rule);
                }
            } else {
                foreach ($rule->getLiterals() as $otherLiteral) {
                    if ($literal !== $otherLiteral && !$decisions->satisfy($otherLiteral)) {
                        if ($decisions->conflict($otherLiteral)) {
                            return $rule;
                        }

                        $decisions->decide($otherLiteral, $level, $rule);
                    }
                }
            }

            $prevSlot = $slot;
        }

        return null;
    }

    protected function moveWatch(int $fromLiteral, int $toLiteral, RuleWatchNode $node): void
    {
        $prevSlot = -1;
        $slot = $this->watchHeads[$fromLiteral] ?? -1;
        while ($slot !== -1) {
            $chunk = $slot >> self::CHUNK_SHIFT;
            $offset = $slot & self::CHUNK_MASK;
            $nextSlot = $this->slotNext[$chunk][$offset];
            if ($this->slotNodes[$chunk][$offset >> 1] === $node) {
                $this->moveSlot($fromLiteral, $toLiteral, $node, $slot, $prevSlot, $nextSlot);

                return;
            }
            $prevSlot = $slot;
            $slot = $nextSlot;
        }

        throw new \OutOfRangeException('Watch node not found in watch list for literal '.$fromLiteral);
    }

    private function moveSlot(int $fromLiteral, int $toLiteral, RuleWatchNode $node, int $slot, int $prevSlot, int $nextSlot): void
    {
        // Restore watched literals if an overridden moveWatch() mutates before throwing
        $prevWatch1 = $node->watch1;
        $prevWatch2 = $node->watch2;
        try {
            $node->moveWatch($fromLiteral, $toLiteral);
        } catch (\Throwable $e) {
            $node->watch1 = $prevWatch1;
            $node->watch2 = $prevWatch2;
            throw $e;
        }

        if ($prevSlot !== -1) {
            $this->slotNext[$prevSlot >> self::CHUNK_SHIFT][$prevSlot & self::CHUNK_MASK] = $nextSlot;
        } elseif ($nextSlot !== -1) {
            $this->watchHeads[$fromLiteral] = $nextSlot;
        } else {
            unset($this->watchHeads[$fromLiteral]);
        }

        $destHead = $this->watchHeads[$toLiteral] ?? -1;
        $this->slotNext[$slot >> self::CHUNK_SHIFT][$slot & self::CHUNK_MASK] = $destHead;
        $this->watchHeads[$toLiteral] = $slot;

        if ($prevSlot === -1 && $nextSlot === -1 && $destHead !== -1) {
            $this->maybeCompactWatchHeads();
        }
    }

    private function maybeCompactWatchHeads(): void
    {
        $count = \count($this->watchHeads);
        // Recording the count just before each decrease captures every peak.
        $this->watchHeadsPeakCount = \max($this->watchHeadsPeakCount, $count + 1);
        if ($this->watchHeadsPeakCount >= 64 && $count * 4 <= $this->watchHeadsPeakCount) {
            $rebuilt = [];
            foreach ($this->watchHeads as $key => $head) {
                $rebuilt[$key] = $head;
            }
            $this->watchHeads = $rebuilt;
            $this->watchHeadsPeakCount = $count;
        }
    }
}
