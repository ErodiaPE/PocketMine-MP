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

namespace pocketmine\entity\object;

use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\entity\projectile\Trident;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;
use pocketmine\ServerProperties;

final class LightningBolt extends Entity implements NeverSavedWithChunkEntity{

	public static function getNetworkTypeId() : string{ return EntityIds::LIGHTNING_BOLT; }

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.0, 0.0); }

	protected function getInitialDragMultiplier() : float{ return 0.0; }

	protected function getInitialGravity() : float{ return 0.0; }

	public function canSaveWithChunk() : bool{ return false; }

	public function canBeCollidedWith() : bool{ return false; }

	public function strike(?Entity $source) : void{
		$this->spawnToAll();
		$pos = $this->location;
		$area = new AxisAlignedBB($pos->x - 3, $pos->y - 3, $pos->z - 3, $pos->x + 3, $pos->y + 9, $pos->z + 3);
		foreach($this->getWorld()->getNearbyEntities($area, $this) as $target){
			if(!$target instanceof Living || !$target->isAlive()){
				continue;
			}
			if($target instanceof Player && ($source instanceof Player || $source instanceof Trident) && $target !== $source && !$this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP)){
				continue;
			}
			$event = new EntityDamageByEntityEvent($source ?? $this, $target, EntityDamageEvent::CAUSE_LIGHTNING, 5, knockBack: 0);
			$target->attack($event);
			if(!$event->isCancelled() && $target->isAlive()){
				$target->setOnFire(8);
			}
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		parent::entityBaseTick($tickDiff);
		if($this->ticksLived >= 2){
			$this->flagForDespawn();
		}
		return true;
	}
}
