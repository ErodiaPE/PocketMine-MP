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

use pocketmine\block\utils\CreakingHeartState;
use pocketmine\block\utils\FortuneDropHelper;
use pocketmine\block\utils\PillarRotation;
use pocketmine\block\utils\PillarRotationTrait;
use pocketmine\block\utils\WoodType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\world\World;
use function mt_rand;

/**
 * The creaking mob isn't implemented; only the block's own states are.
 */
class CreakingHeart extends Opaque implements PillarRotation{
	use PillarRotationTrait{
		describeBlockOnlyState as private describeAxis;
	}

	private CreakingHeartState $state = CreakingHeartState::UPROOTED;
	private bool $natural = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$this->describeAxis($w);
		$w->enum($this->state);
		$w->bool($this->natural);
	}

	public function getState() : CreakingHeartState{ return $this->state; }

	/** @return $this */
	public function setState(CreakingHeartState $state) : self{
		$this->state = $state;
		return $this;
	}

	/** Whether this heart was generated as part of a tree, rather than placed by a player */
	public function isNatural() : bool{ return $this->natural; }

	/** @return $this */
	public function setNatural(bool $natural) : self{
		$this->natural = $natural;
		return $this;
	}

	public function onNearbyBlockChange() : void{
		$this->updateState();
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$this->updateState();
	}

	private function updateState() : void{
		$state = $this->computeState();
		if($state !== $this->state){
			$this->state = $state;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}

	private function computeState() : CreakingHeartState{
		foreach([Facing::UP, Facing::DOWN, Facing::NORTH, Facing::SOUTH, Facing::WEST, Facing::EAST] as $side){
			if(Facing::axis($side) !== $this->axis){
				continue;
			}
			$log = $this->getSide($side);
			if(!($log instanceof Wood) || $log->getWoodType() !== WoodType::PALE_OAK || $log->getAxis() !== $this->axis){
				return CreakingHeartState::UPROOTED;
			}
		}
		$time = $this->position->getWorld()->getTimeOfDay();
		return $time >= World::TIME_NIGHT && $time < World::TIME_SUNRISE ? CreakingHeartState::AWAKE : CreakingHeartState::DORMANT;
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [VanillaBlocks::RESIN_CLUMP()->asItem()->setCount(FortuneDropHelper::discrete($item, 1, 3))];
	}

	protected function getXpDropAmount() : int{
		return $this->natural ? mt_rand(20, 24) : 0;
	}
}
