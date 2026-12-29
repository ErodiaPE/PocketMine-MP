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

use pocketmine\block\tile\DriedGhast as TileDriedGhast;
use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\HappyGhast;
use pocketmine\entity\Location;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\world\particle\HappyVillagerParticle;
use pocketmine\world\particle\MobSpawnParticle;
use pocketmine\world\sound\DriedGhastSound;
use function max;
class DriedGhast extends Transparent implements HorizontalFacing, Waterloggable{
	use FacesOppositePlacingPlayerTrait{
		describeBlockOnlyState as private describeFacing;
	}

	public const MAX_REHYDRATION_LEVEL = 3;
	public const REHYDRATION_STAGE_TICKS = 5 * 60 * 20;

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
		// Older chunks can have a dried ghast block state without its timer tile.
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDriedGhast){
			$this->resumeHydration();
		}
		if($this->getWater() !== null){
			$center = $this->position->add(0.5, 0.5, 0.5);
			$world->addParticle($center, new HappyVillagerParticle());
			$world->addSound($center, DriedGhastSound::AMBIENT_WATER);
		}else{
			$support = $this->getSide(Facing::DOWN)->getTypeId();
			if($support === BlockTypeIds::SOUL_SAND || $support === BlockTypeIds::SOUL_SOIL){
				$world->addSound($this->position, DriedGhastSound::AMBIENT);
			}
		}
	}

	/** @internal Starts, reverses or resumes the timer after a water or chunk change. */
	public function resumeHydration(bool $playSoakSound = false) : void{
		$world = $this->position->getWorld();
		$water = $this->getWater();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDriedGhast){
			if($water === null && $this->rehydrationLevel === 0){
				return;
			}
			$tile = new TileDriedGhast($world, $this->position);
			$world->addTile($tile);
		}
		if($water === null && $this->rehydrationLevel === 0){
			$tile->stopTimer();
			return;
		}

		$wet = $water !== null;
		$changed = $tile->resumeTimer($wet);
		$world->scheduleDelayedBlockUpdate($this->position, max(1, $tile->getRemainingTicks()));
		if($wet && $changed && $playSoakSound){
			$center = $this->position->add(0.5, 0.5, 0.5);
			$world->addParticle($center, new HappyVillagerParticle());
			$world->addSound($center, DriedGhastSound::SOAK);
		}
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDriedGhast){
			return;
		}

		$water = $this->getWater();
		if($tile->isHydrating() !== ($water !== null) || $tile->getRemainingTicks() > 0){
			$this->resumeHydration();
			return;
		}
		$tile->stopTimer();
		$center = $this->position->add(0.5, 0.5, 0.5);
		if($water !== null && $this->rehydrationLevel === self::MAX_REHYDRATION_LEVEL){
			$world->setBlock($this->position, $water);
			$yaw = match($this->facing){
				Facing::NORTH => 180.0,
				Facing::EAST => 270.0,
				Facing::WEST => 90.0,
				default => 0.0
			};
			$ghastling = new HappyGhast(Location::fromObject($this->position->add(0.5, 0, 0.5), $world, $yaw, 0));
			$ghastling->setBaby(true);
			$ghastling->spawnToAll();
			$world->addParticle($center, new MobSpawnParticle(1, 1));
			$world->addSound($center, DriedGhastSound::STATE_CHANGE);
			return;
		}

		$next = clone $this;
		$next->setRehydrationLevel($this->rehydrationLevel + ($water !== null ? 1 : -1));
		$world->setBlock($this->position, $next);
		$next->resumeHydration();
		$world->addSound($center, DriedGhastSound::STATE_CHANGE);
		if($water !== null){
			$world->addParticle($center, new HappyVillagerParticle());
		}
	}
}
