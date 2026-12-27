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

namespace pocketmine\item;

use pocketmine\entity\projectile\Arrow;
use pocketmine\event\entity\EntityDamageByBlockEvent;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\player\Player;

final class Shield extends Durable implements Releasable{
	public const RAISE_TICKS = 5;
	public const DISABLE_TICKS = 100;

	public function getMaxStackSize() : int{
		return 1;
	}

	public function getMaxDurability() : int{
		return 336;
	}

	public function getCooldownTag() : string{
		return ItemCooldownTags::SHIELD;
	}

	public function canStartUsingItem(Player $player) : bool{
		return $player->getServer()->getExperiments()->isEnabled(BedrockExperiments::OFFHAND_PARITY);
	}

	public function onReleaseUsing(Player $player, array &$returnedItems) : ItemUseResult{
		return ItemUseResult::SUCCESS;
	}

	public function canBlock(Player $player, EntityDamageByEntityEvent|EntityDamageByBlockEvent $source) : bool{
		$direction = $player->getDirectionPlane();
		if($source instanceof EntityDamageByBlockEvent){
			if($source->getCause() !== EntityDamageEvent::CAUSE_BLOCK_EXPLOSION){
				return false;
			}
			$origin = $source->getDamager()->getPosition()->add(0.5, 0.5, 0.5);
		}else{
			$attacker = $source instanceof EntityDamageByChildEntityEvent ? $source->getChild() : $source->getDamager();
			if($attacker === null){
				return false;
			}
			$cause = $source->getCause();
			if($cause === EntityDamageEvent::CAUSE_PROJECTILE){
				if($attacker instanceof Arrow && $attacker->getPiercingLevel() > 0){
					return false;
				}
				//Use the incoming trajectory, even if the shooter has since moved behind the player.
				$motion = $attacker->getMotion();
				return $direction->x * $motion->x + $direction->y * $motion->z < 0;
			}
			if($cause !== EntityDamageEvent::CAUSE_ENTITY_ATTACK && $cause !== EntityDamageEvent::CAUSE_ENTITY_EXPLOSION && $cause !== EntityDamageEvent::CAUSE_BLOCK_EXPLOSION){
				return false;
			}
			$origin = $attacker->getPosition();
		}
		$offset = $origin->subtractVector($player->getPosition());
		return $direction->x * $offset->x + $direction->y * $offset->z > 0;
	}
}
