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
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\player\Player;

class Spear extends TieredTool{

	public function getAttackPoints() : int{
		return $this->tier->getBaseAttackPoints() - 3;
	}

	public function getCooldownTag() : string{
		return "spear";
	}

	public function getCooldownTicks() : int{
		return match($this->tier){
			ToolTier::WOOD => 13,
			ToolTier::STONE => 15,
			ToolTier::COPPER => 17,
			ToolTier::IRON, ToolTier::GOLD => 19,
			ToolTier::DIAMOND => 21,
			ToolTier::NETHERITE => 23
		};
	}

	/** @internal Applies once per jab, even if the jab missed. */
	public function onJab(Player $player) : void{
		$player->resetItemCooldown($this);
		$level = $this->getEnchantmentLevel(VanillaEnchantments::LUNGE());
		if($level <= 0 || $player->isGliding() || $player->isInWater() || ($player->hasFiniteResources() && $player->getHungerManager()->getFood() < 6)){
			return;
		}

		$boost = $player->getDirectionVector()->withComponents(null, 0, null)->multiply(0.458 * $level);
		if($player->setMotion($player->getMotion()->addVector($boost)) && $player->hasFiniteResources()){
			$player->getHungerManager()->exhaust(4 * $level);
			$this->applyDamage(1);
		}
	}

	public function onAttackEntity(Entity $victim, array &$returnedItems) : bool{
		return $this->applyDamage(1);
	}
}
