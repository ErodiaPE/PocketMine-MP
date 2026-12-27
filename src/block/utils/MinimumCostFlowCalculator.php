<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\Liquid;
use pocketmine\math\Facing;
use pocketmine\world\World;
use function array_fill_keys;
use function count;
use function intdiv;
use function min;

/**
 * Calculates the path(s) of least resistance for liquid flow.
 */
final class MinimumCostFlowCalculator{

	private const CAN_FLOW_DOWN = 1;
	private const CAN_FLOW = 0;
	private const BLOCKED = -1;

	/** @var int[] */
	private array $flowCostVisited = [];

	/**
	 * @phpstan-param \Closure(Block) : bool $canFlowInto
	 */
	public function __construct(
		private World $world,
		private int $flowDecayPerBlock,
		private \Closure $canFlowInto
	){}

	/**
	 * Returns the distance to the closest block which the liquid can fall into. This is a breadth-first search, so every
	 * block is looked at only once, no matter how many paths lead to it.
	 */
	private function calculateFlowCost(int $blockX, int $blockY, int $blockZ, int $maxCost, int $originOpposite) : int{
		$queue = [[$blockX, $blockZ]];
		$queued = [World::blockHash($blockX, $blockY, $blockZ) => true];

		for($cost = 1; $cost <= $maxCost && count($queue) > 0; ++$cost){
			$nextQueue = [];
			foreach($queue as [$currentX, $currentZ]){
				foreach(Facing::HORIZONTAL as $j){
					if($j === $originOpposite){
						continue;
					}
					[$dx, , $dz] = Facing::OFFSET[$j];
					$x = $currentX + $dx;
					$z = $currentZ + $dz;
					$hash = World::blockHash($x, $blockY, $z);
					if(isset($queued[$hash])){
						continue;
					}
					$queued[$hash] = true;

					if(!isset($this->flowCostVisited[$hash])){
						if(!$this->world->isInWorld($x, $blockY, $z) || !$this->canFlowInto($this->world->getBlockAt($x, $blockY, $z))){
							$this->flowCostVisited[$hash] = self::BLOCKED;
						}elseif($this->canFlowDownInto($this->world->getBlockAt($x, $blockY - 1, $z))){
							$this->flowCostVisited[$hash] = self::CAN_FLOW_DOWN;
						}else{
							$this->flowCostVisited[$hash] = self::CAN_FLOW;
						}
					}

					$status = $this->flowCostVisited[$hash];
					if($status === self::CAN_FLOW_DOWN){
						return $cost;
					}
					if($status === self::CAN_FLOW){
						$nextQueue[] = [$x, $z];
					}
				}
			}
			$queue = $nextQueue;
		}

		return 1000;
	}

	/**
	 * @return int[]
	 */
	public function getOptimalFlowDirections(int $originX, int $originY, int $originZ, ?Block $host = null) : array{
		$flowCost = array_fill_keys(Facing::HORIZONTAL, 1000);
		$maxCost = intdiv(4, $this->flowDecayPerBlock);
		foreach(Facing::HORIZONTAL as $j){
			[$dx, $dy, $dz] = Facing::OFFSET[$j];
			if($host?->blocksWaterFlow($j) === true){
				unset($flowCost[$j]);
				continue;
			}
			$x = $originX + $dx;
			$y = $originY + $dy;
			$z = $originZ + $dz;

			if(!$this->world->isInWorld($x, $y, $z) || !$this->canFlowInto($this->world->getBlockAt($x, $y, $z))){
				$this->flowCostVisited[World::blockHash($x, $y, $z)] = self::BLOCKED;
			}elseif($this->canFlowDownInto($this->world->getBlockAt($x, $y - 1, $z))){
				$this->flowCostVisited[World::blockHash($x, $y, $z)] = self::CAN_FLOW_DOWN;
				$flowCost[$j] = $maxCost = 0;
			}elseif($maxCost > 0){
				$this->flowCostVisited[World::blockHash($x, $y, $z)] = self::CAN_FLOW;
				$flowCost[$j] = $this->calculateFlowCost($x, $y, $z, $maxCost, Facing::opposite($j));
				$maxCost = min($maxCost, $flowCost[$j]);
			}
		}

		$this->flowCostVisited = [];

		if($flowCost === []){
			return [];
		}
		$minCost = min($flowCost);

		$isOptimalFlowDirection = [];

		foreach($flowCost as $facing => $cost){
			if($cost === $minCost){
				$isOptimalFlowDirection[] = $facing;
			}
		}

		return $isOptimalFlowDirection;
	}

	private function canFlowDownInto(Block $block) : bool{
		// A source below is a drop for pathfinding even though it cannot be overwritten.
		return $block instanceof Liquid || $this->canFlowInto($block);
	}

	private function canFlowInto(Block $block) : bool{
		return ($this->canFlowInto)($block);
	}
}
