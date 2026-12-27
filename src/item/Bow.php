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

use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\Projectile;
use pocketmine\event\entity\EntityShootBowEvent;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\player\Player;
use pocketmine\world\sound\BowShootSound;
use function intdiv;
use function min;

class Bow extends Tool implements Releasable{

	public function getFuelTime() : int{
		return 200;
	}

	public function getMaxDurability() : int{
		return 385;
	}

	public function onReleaseUsing(Player $player, array &$returnedItems) : ItemUseResult{
		$ammo = Arrow::findAmmunition($player);
		if($player->hasFiniteResources() && $ammo === null){
			return ItemUseResult::FAIL;
		}
		$arrow = $ammo[2] ?? VanillaItems::ARROW();

		$location = $player->getLocation();

		$diff = $player->getItemUseDuration();
		$p = $diff / 20;
		$baseForce = min((($p ** 2) + $p * 2) / 3, 1);

		$entity = new ArrowEntity(Location::fromObject(
			$player->getEyePos(),
			$player->getWorld(),
			($location->yaw > 180 ? 360 : 0) - $location->yaw,
			-$location->pitch
		), $player, $baseForce >= 1);
		$entity->setMotion($player->getDirectionVector());
		$entity->setPickupItem($arrow);

		$infinity = $arrow->getPotionType() === null && $this->hasEnchantment(VanillaEnchantments::INFINITY());
		if($infinity || !$player->hasFiniteResources()){
			$entity->setPickupMode(ArrowEntity::PICKUP_CREATIVE);
		}
		if(($punchLevel = $this->getEnchantmentLevel(VanillaEnchantments::PUNCH())) > 0){
			$entity->setPunchKnockback($punchLevel);
		}
		if(($powerLevel = $this->getEnchantmentLevel(VanillaEnchantments::POWER())) > 0){
			$entity->setBaseDamage($entity->getBaseDamage() + (($powerLevel + 1) / 2));
		}
		if($this->hasEnchantment(VanillaEnchantments::FLAME())){
			$entity->setOnFire(intdiv($entity->getFireTicks(), 20) + 100);
		}
		$ev = new EntityShootBowEvent($player, $this, $entity, $baseForce * 3, $player->getInteractionHand());

		if($baseForce < 0.1 || $diff < 5 || $player->isSpectator()){
			$ev->cancel();
		}

		$ev->call();

		$entity = $ev->getProjectile(); //This might have been changed by plugins

		if($entity->isClosed() || $entity->isFlaggedForDespawn()){
			return ItemUseResult::FAIL;
		}
		if($ev->isCancelled()){
			$entity->flagForDespawn();
			return ItemUseResult::FAIL;
		}

		$entity->setMotion($entity->getMotion()->multiply($ev->getForce()));

		if($entity instanceof Projectile && !$entity->callLaunchEvent()){
			return ItemUseResult::FAIL;
		}

		if($player->hasFiniteResources()){
			if($ammo === null || ($currentAmmo = $ammo[0]->getItem($ammo[1]))->isNull() || !$currentAmmo->canStackWith($arrow)){
				$entity->flagForDespawn();
				return ItemUseResult::FAIL;
			}
			if(!$infinity){
				[$inventory, $slot] = $ammo;
				$inventory->setItem($slot, $currentAmmo->setCount($currentAmmo->getCount() - 1));
			}
			$this->applyDamage(1);
		}
		$entity->spawnToAll();
		if($entity instanceof Projectile){
			$location->getWorld()->addSound($location, new BowShootSound());
		}

		return ItemUseResult::SUCCESS;
	}

	public function canStartUsingItem(Player $player) : bool{
		return !$player->hasFiniteResources() || Arrow::findAmmunition($player) !== null;
	}
}
