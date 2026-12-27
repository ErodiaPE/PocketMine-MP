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

use pocketmine\block\utils\CompostChance;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function mt_rand;

class Composter extends Transparent implements Waterloggable{
	/** At this level the compost is maturing into bone meal */
	public const FULL_LEVEL = 7;
	/** At this level bone meal can be collected */
	public const READY_LEVEL = 8;

	private const MATURE_DELAY_TICKS = 20;

	private int $fillLevel = 0;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(0, self::READY_LEVEL, $this->fillLevel);
	}

	public function getFillLevel() : int{ return $this->fillLevel; }

	/** @return $this */
	public function setFillLevel(int $fillLevel) : self{
		if($fillLevel < 0 || $fillLevel > self::READY_LEVEL){
			throw new \InvalidArgumentException("Fill level must be in range 0-" . self::READY_LEVEL);
		}
		$this->fillLevel = $fillLevel;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		$result = [AxisAlignedBB::one()->trim(Facing::UP, 14 / 16)];
		foreach(Facing::HORIZONTAL as $side){
			$result[] = AxisAlignedBB::one()->trim(Facing::opposite($side), 14 / 16);
		}
		return $result;
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === Facing::UP ? SupportType::EDGE : SupportType::NONE;
	}

	/** Consumes one compostable item, even if it does not raise the fill level. */
	public function compost(Item $item) : bool{
		if($this->fillLevel >= self::FULL_LEVEL || $item->isNull()){
			return false;
		}
		$chance = CompostChance::get($item);
		if($chance === 0){
			return false;
		}
		$item->pop();
		//the first item always fills an empty composter
		if($this->fillLevel === 0 || mt_rand(1, 100) <= $chance){
			++$this->fillLevel;
			$world = $this->position->getWorld();
			$world->setBlock($this->position, $this);
			if($this->fillLevel === self::FULL_LEVEL){
				$world->scheduleDelayedBlockUpdate($this->position, self::MATURE_DELAY_TICKS);
			}
		}
		return true;
	}

	public function takeBoneMeal() : ?Item{
		if($this->fillLevel !== self::READY_LEVEL){
			return null;
		}
		$this->fillLevel = 0;
		$this->position->getWorld()->setBlock($this->position, $this);
		return VanillaItems::BONE_MEAL();
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(($boneMeal = $this->takeBoneMeal()) !== null){
			$this->position->getWorld()->dropItem($this->position->add(0.5, 1, 0.5), $boneMeal);
			return true;
		}
		if($this->fillLevel === self::FULL_LEVEL){
			//scheduled updates are lost on chunk unload
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::MATURE_DELAY_TICKS);
			return true;
		}
		return $this->compost($item);
	}

	public function onNearbyBlockChange() : void{
		if($this->fillLevel === self::FULL_LEVEL){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::MATURE_DELAY_TICKS);
		}
	}

	public function onScheduledUpdate() : void{
		if($this->fillLevel === self::FULL_LEVEL){
			$this->fillLevel = self::READY_LEVEL;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		$drops = [$this->asItem()];
		if($this->fillLevel === self::READY_LEVEL){
			$drops[] = VanillaItems::BONE_MEAL();
		}
		return $drops;
	}

	public function getFuelTime() : int{
		return 300;
	}

	public function getFlameEncouragement() : int{
		return 5;
	}

	public function getFlammability() : int{
		return 20;
	}
}
