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

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\SupportType;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByBlockEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;

/**
 * TODO: leather boots can't walk on it server-side, as collision boxes don't depend on the entity
 */
class PowderSnow extends Transparent{
	private const FREEZE_DELAY_TICKS = 140;
	private const FREEZE_DAMAGE_PERIOD_TICKS = 40;

	/**
	 * @var \WeakMap|null entity => [first tick inside, last tick inside, last damage tick]
	 * @phpstan-var \WeakMap<Entity, array{int, int, int}>|null
	 */
	private static ?\WeakMap $freezing = null;

	protected function recalculateCollisionBoxes() : array{
		return [];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		$entity->resetFallDistance();
		if($entity->isOnFire()){
			$entity->extinguish();
			return !BlockEventHelper::melt($this, VanillaBlocks::AIR());
		}
		if($entity instanceof Living && !$this->isProtected($entity)){
			$this->freeze($entity);
		}
		return true;
	}

	private function isProtected(Living $entity) : bool{
		foreach($entity->getArmorInventory()->getContents() as $item){
			switch($item->getTypeId()){
				case ItemTypeIds::LEATHER_CAP:
				case ItemTypeIds::LEATHER_TUNIC:
				case ItemTypeIds::LEATHER_PANTS:
				case ItemTypeIds::LEATHER_BOOTS:
					return true;
			}
		}
		return false;
	}

	private function freeze(Living $entity) : void{
		self::$freezing ??= new \WeakMap();
		$now = $this->position->getWorld()->getServer()->getTick();
		[$first, $last, $lastDamage] = self::$freezing[$entity] ?? [$now, $now, 0];
		if($now - $last > 1){ //left the snow in the meantime
			$first = $now;
		}
		if($now - $first >= self::FREEZE_DELAY_TICKS && $now - $lastDamage >= self::FREEZE_DAMAGE_PERIOD_TICKS){
			$lastDamage = $now;
			$entity->attack(new EntityDamageByBlockEvent($this, $entity, EntityDamageEvent::CAUSE_CUSTOM, 1));
		}
		self::$freezing[$entity] = [$first, $now, $lastDamage];
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return []; //only obtainable with a bucket
	}
}
