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

namespace pocketmine\block;

use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use function mt_rand;

/**
 * The engine has no waterlogging, so water next to the block is what rehydrates it. The ghastling mob isn't
 * implemented, so a fully rehydrated ghast stays as a block.
 */
class DriedGhast extends Transparent implements HorizontalFacing{
	use FacesOppositePlacingPlayerTrait{
		describeBlockOnlyState as private describeFacing;
	}

	public const MAX_REHYDRATION_LEVEL = 3;

	private int $rehydrationLevel = 0;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$this->describeFacing($w);
		$w->boundedIntAuto(0, self::MAX_REHYDRATION_LEVEL, $this->rehydrationLevel);
	}

	public function getRehydrationLevel() : int{ return $this->rehydrationLevel; }

	/** @return $this */
	public function setRehydrationLevel(int $rehydrationLevel) : self{
		if($rehydrationLevel < 0 || $rehydrationLevel > self::MAX_REHYDRATION_LEVEL){
			throw new \InvalidArgumentException("Rehydration level must be in range 0-" . self::MAX_REHYDRATION_LEVEL);
		}
		$this->rehydrationLevel = $rehydrationLevel;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(3 / 16, 0, 3 / 16)->trim(Facing::UP, 6 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		//random ticks survive chunk reloads, unlike scheduled updates
		if(mt_rand(0, 4) !== 0){
			return;
		}
		$wet = false;
		foreach([Facing::UP, Facing::DOWN, Facing::NORTH, Facing::SOUTH, Facing::WEST, Facing::EAST] as $side){
			if($this->getSide($side) instanceof Water){
				$wet = true;
				break;
			}
		}
		$level = $this->rehydrationLevel + ($wet ? 1 : -1);
		if($level >= 0 && $level <= self::MAX_REHYDRATION_LEVEL){
			$this->rehydrationLevel = $level;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}
}
