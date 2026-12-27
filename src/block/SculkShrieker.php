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

use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;

final class SculkShrieker extends Transparent implements Waterloggable{
	private const SHRIEK_TICKS = 90;

	protected bool $active = false;
	protected bool $canSummon = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->active);
		$w->bool($this->canSummon);
	}

	public function isActive() : bool{ return $this->active; }

	/** @return $this */
	public function setActive(bool $active) : self{
		$this->active = $active;
		return $this;
	}

	public function canSummon() : bool{ return $this->canSummon; }

	/** @return $this */
	public function setCanSummon(bool $canSummon) : self{
		$this->canSummon = $canSummon;
		return $this;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	protected function getXpDropAmount() : int{
		return 5;
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === Facing::DOWN ? SupportType::FULL : SupportType::NONE;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim(Facing::UP, 0.5)];
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		return !$entity instanceof Player || $entity->isSpectator() || !$this->shriek();
	}

	public function shriek() : bool{
		if($this->active){
			return false;
		}
		$this->active = true;
		$world = $this->position->getWorld();
		$world->setBlock($this->position, $this);
		$world->scheduleDelayedBlockUpdate($this->position, self::SHRIEK_TICKS);
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$world->broadcastPacketToViewers($centre, LevelEventPacket::create(LevelEvent::PARTICLE_SCULK_SHRIEK, 0, $centre));
		if($this->getWater() === null){
			$world->broadcastPacketToViewers($centre, LevelSoundEventPacket::nonActorSound(LevelSoundEvent::BLOCK_SCULK_SHRIEKER_SHRIEK, $centre, false));
		}
		if($this->canSummon){
			$radius = 40;
			$area = (new AxisAlignedBB($centre->x, $centre->y, $centre->z, $centre->x, $centre->y, $centre->z))->expandedCopy($radius, $radius, $radius);
			foreach($world->getNearbyEntities($area) as $entity){
				if($entity instanceof Player && $entity->isSurvival() && $entity->getPosition()->distanceSquared($centre) <= $radius ** 2){
					$entity->getEffects()->add(new EffectInstance(VanillaEffects::DARKNESS(), 260));
				}
			}
		}
		return true;
	}

	public function onNearbyBlockChange() : void{
		$this->resumeUpdates();
	}

	/** @internal Resumes a shriek read from disk. */
	public function resumeUpdates() : void{
		//scheduled updates aren't saved, so this recovers a shriek interrupted by a restart
		if($this->active){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::SHRIEK_TICKS);
		}
	}

	public function onScheduledUpdate() : void{
		if($this->active){
			$this->active = false;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}
}
