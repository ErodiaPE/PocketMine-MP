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
use pocketmine\block\BlockTypeIds;
use pocketmine\math\Facing;
use pocketmine\world\format\Chunk;
use function mt_rand;

/** @internal Used by the spike variants that grow from a random tick at the tip. */
trait SpikeGrowthTrait{

	public function ticksRandomly() : bool{
		return $this->isHanging() && $this->getThickness() === DripstoneThickness::TIP;
	}

	public function onRandomTick() : void{
		if(mt_rand(1, 5625) <= 64){
			$this->growColumn(!self::GROWS_STALAGMITES || mt_rand(0, 1) === 0);
		}
	}

	/** Attempts one growth step from this hanging tip. */
	public function growColumn(bool $stalactite) : void{
		if(!$this->ticksRandomly() || (!$stalactite && !self::GROWS_STALAGMITES)){
			return;
		}

		$pos = $this->getPosition();
		$world = $pos->getWorld();
		$x = $pos->getFloorX();
		$z = $pos->getFloorZ();
		if(!$world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) || $this->getWater() !== null){
			return;
		}

		for($length = 1; $length < self::MAX_GROWING_LENGTH; ++$length){
			if(!$world->isInWorld($x, $pos->getFloorY() + $length, $z)){
				return;
			}
			$support = $this->getSide(Facing::UP, $length);
			if($support->getTypeId() === self::GROWTH_SUPPORT){
				$target = $stalactite ? $this->getSide(Facing::DOWN) : $this->findStalagmiteGrowthTarget();
				if($target !== null && $target->getTypeId() === BlockTypeIds::AIR){
					$targetY = $target->getPosition()->getFloorY();
					if($world->isInWorld($x, $targetY, $z) && $this->canGrowAt($target)){
						$spike = (clone $this)->setHanging($stalactite);
						$spike->setThickness($spike->calculateThickness($target));
						BlockEventHelper::grow($target, $spike, null);
					}
				}
				return;
			}
			if(!$support instanceof self || !$support->hasSameTypeId($this) || !$support->isHanging()){
				return;
			}
		}
	}

	protected function canGrowAt(Block $target) : bool{
		return true;
	}

	private function findStalagmiteGrowthTarget() : ?Block{
		$target = null;
		for($distance = 1; $distance <= 10; ++$distance){
			$block = $this->getSide(Facing::DOWN, $distance);
			if($block->getTypeId() === BlockTypeIds::AIR){
				$target = $block;
				continue;
			}
			if($block instanceof self && $block->hasSameTypeId($this) && !$block->isHanging()){
				return $block->getThickness() === DripstoneThickness::TIP && $block->getWater() === null ? $target : null;
			}
			return $block->getSupportType(Facing::UP) === SupportType::FULL ? $target : null;
		}
		return null;
	}
}
