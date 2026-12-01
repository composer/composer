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

    /** @var array<int, array<int, RuleWatchNode>> */
    private $slotNodes = [];

    /** @var array<int, array<int, int>> */
    private $slotNext = [];

    /** @var int */
    private $nextSlot = 0;

    public function insert(RuleWatchNode $node): void
    {
        $rule = $node->getRule();
        if ($rule->isAssertion()) {
            return;
        }

        if (!$rule instanceof MultiConflictRule) {
            $slot = $this->nextSlot++;
            $chunk = $slot >> self::CHUNK_SHIFT;
            $offset = $slot & self::CHUNK_MASK;
            $this->slotNodes[$chunk][$offset] = $node;
            $this->slotNext[$chunk][$offset] = $this->watchHeads[$node->watch1] ?? -1;
            $this->watchHeads[$node->watch1] = $slot;

            $slot = $this->nextSlot++;
            $chunk = $slot >> self::CHUNK_SHIFT;
            $offset = $slot & self::CHUNK_MASK;
            $this->slotNodes[$chunk][$offset] = $node;
            $this->slotNext[$chunk][$offset] = $this->watchHeads[$node->watch2] ?? -1;
            $this->watchHeads[$node->watch2] = $slot;
        } else {
            foreach ($rule->getLiterals() as $literal) {
                $slot = $this->nextSlot++;
                $chunk = $slot >> self::CHUNK_SHIFT;
                $offset = $slot & self::CHUNK_MASK;
                $this->slotNodes[$chunk][$offset] = $node;
                $this->slotNext[$chunk][$offset] = $this->watchHeads[$literal] ?? -1;
                $this->watchHeads[$literal] = $slot;
            }
        }

        $count = \count($this->watchHeads);
        if ($count > $this->watchHeadsPeakCount) {
            $this->watchHeadsPeakCount = $count;
        }
    }

    public function propagateLiteral(int $decidedLiteral, int $level, Decisions $decisions): ?Rule
    {
        $literal = -$decidedLiteral;

        if (!isset($this->watchHeads[$literal])) {
            return null;
        }

        $slotNodes = $this->slotNodes;
        $prevSlot = -1;
        $slot = $this->watchHeads[$literal];

        while ($slot !== -1) {
            $chunk = $slot >> self::CHUNK_SHIFT;
            $offset = $slot & self::CHUNK_MASK;
            $nextSlot = $this->slotNext[$chunk][$offset];
            $node = $slotNodes[$chunk][$offset];
            $rule = $node->getRule();

            if (!$rule instanceof MultiConflictRule) {
                $otherWatch = $node->getOtherWatch($literal);

                if (!$rule->isDisabled() && !$decisions->satisfy($otherWatch)) {
                    $alternativeLiteral = null;
                    foreach ($rule->getLiterals() as $ruleLiteral) {
                        if ($ruleLiteral !== $literal && $ruleLiteral !== $otherWatch && !$decisions->conflict($ruleLiteral)) {
                            $alternativeLiteral = $ruleLiteral;
                            break;
                        }
                    }

                    if ($alternativeLiteral !== null) {
                        $prevWatch1 = $node->watch1;
                        $prevWatch2 = $node->watch2;
                        try {
                            $node->moveWatch($literal, $alternativeLiteral);
                        } catch (\Throwable $e) {
                            $node->watch1 = $prevWatch1;
                            $node->watch2 = $prevWatch2;
                            throw $e;
                        }

                        $sourceDrained = false;
                        if ($prevSlot !== -1) {
                            $this->slotNext[$prevSlot >> self::CHUNK_SHIFT][$prevSlot & self::CHUNK_MASK] = $nextSlot;
                        } elseif ($nextSlot !== -1) {
                            $this->watchHeads[$literal] = $nextSlot;
                        } else {
                            unset($this->watchHeads[$literal]);
                            $sourceDrained = true;
                        }

                        $destHead = $this->watchHeads[$alternativeLiteral] ?? -1;
                        $this->slotNext[$chunk][$offset] = $destHead;
                        $this->watchHeads[$alternativeLiteral] = $slot;

                        if ($destHead === -1) {
                            $count = \count($this->watchHeads);
                            if ($count > $this->watchHeadsPeakCount) {
                                $this->watchHeadsPeakCount = $count;
                            }
                        } elseif ($sourceDrained) {
                            $this->maybeCompactWatchHeads();
                        }

                        $slot = $nextSlot;
                        continue;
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
            $slot = $nextSlot;
        }

        return null;
    }

    protected function moveWatch(int $fromLiteral, int $toLiteral, RuleWatchNode $node): void
    {
        if (isset($this->watchHeads[$fromLiteral])) {
            $prevSlot = -1;
            $slot = $this->watchHeads[$fromLiteral];

            while ($slot !== -1) {
                $chunk = $slot >> self::CHUNK_SHIFT;
                $offset = $slot & self::CHUNK_MASK;
                $nextSlot = $this->slotNext[$chunk][$offset];
                if ($this->slotNodes[$chunk][$offset] === $node) {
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

                    $sourceDrained = false;
                    if ($prevSlot !== -1) {
                        $this->slotNext[$prevSlot >> self::CHUNK_SHIFT][$prevSlot & self::CHUNK_MASK] = $nextSlot;
                    } elseif ($nextSlot !== -1) {
                        $this->watchHeads[$fromLiteral] = $nextSlot;
                    } else {
                        unset($this->watchHeads[$fromLiteral]);
                        $sourceDrained = true;
                    }

                    $destHead = $this->watchHeads[$toLiteral] ?? -1;
                    $this->slotNext[$chunk][$offset] = $destHead;
                    $this->watchHeads[$toLiteral] = $slot;

                    if ($destHead === -1) {
                        $count = \count($this->watchHeads);
                        if ($count > $this->watchHeadsPeakCount) {
                            $this->watchHeadsPeakCount = $count;
                        }
                    } elseif ($sourceDrained) {
                        $this->maybeCompactWatchHeads();
                    }

                    return;
                }
                $prevSlot = $slot;
                $slot = $nextSlot;
            }
        }

        throw new \OutOfRangeException('Watch node not found in watch list for literal '.$fromLiteral);
    }

    private function maybeCompactWatchHeads(): void
    {
        $count = \count($this->watchHeads);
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
