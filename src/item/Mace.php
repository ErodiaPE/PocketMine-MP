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

use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\player\Player;
use pocketmine\ServerProperties;
use pocketmine\world\sound\MaceSmashSound;
use function max;
use function min;

final class Mace extends Tool{

	public function getMaxDurability() : int{
		return 501;
	}

	public function getEnchantability() : int{
		return 15;
	}

	public function getAttackPoints() : int{
		return 6;
	}

	public function getSmashDamage(float $distance) : float{
		if($distance <= 1.5){
			return 0;
		}
		return 4 * min(3, $distance) + 2 * min(5, max(0, $distance - 3)) + max(0, $distance - 8)
			+ 0.5 * $distance * $this->getEnchantmentLevel(VanillaEnchantments::DENSITY());
	}

	public function getArmorPenetration() : float{
		return min(1, max(0, 0.15 * $this->getEnchantmentLevel(VanillaEnchantments::BREACH())));
	}

	/** @internal Only called for a successful smash. */
	public function onSmash(Player $attacker, Entity $victim) : void{
		$heavy = $attacker->getFallDistance() > 5;
		$attacker->resetFallDistance();
		$burst = $this->getEnchantmentLevel(VanillaEnchantments::WIND_BURST());
		if($burst > 0){
			$attacker->setMotion($attacker->getMotion()->withComponents(null, 1.15 + 0.35 * $burst, null));
		}

		$center = $victim->getPosition();
		$victim->getWorld()->addSound($center, new MaceSmashSound($victim->isOnGround(), $heavy));
		foreach($victim->getWorld()->getNearbyEntities($victim->getBoundingBox()->expandedCopy(2.5, 2.5, 2.5), $victim) as $nearby){
			if(!$nearby instanceof Living || $nearby === $attacker || ($nearby instanceof Player && ($nearby->isSpectator() || !$attacker->getServer()->getConfigGroup()->getConfigBool(ServerProperties::PVP)))){
				continue;
			}
			$delta = $nearby->getPosition()->subtractVector($center);
			$force = (2.5 - $delta->length()) * 0.7 * ($heavy ? 2 : 1);
			if($force > 0){
				$nearby->knockBack($delta->x, $delta->z, $force, 0.7);
			}
		}
	}

	public function onAttackEntity(Entity $victim, array &$returnedItems) : bool{
		return $this->applyDamage(1);
	}
}
