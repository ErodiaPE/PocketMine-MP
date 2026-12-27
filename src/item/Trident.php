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

use pocketmine\block\Block;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\RiptideAttack;
use pocketmine\entity\projectile\Trident as TridentEntity;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\player\Player;
use pocketmine\world\sound\TridentThrowSound;

class Trident extends Tool implements Releasable{
	private const DAMAGE_ON_THROW = 1;
	private const CHARGE_TICKS = 10;

	public function getMaxDurability() : int{
		return 251;
	}

	public function onReleaseUsing(Player $player, array &$returnedItems) : ItemUseResult{
		if($player->getItemUseDuration() < self::CHARGE_TICKS || !$this->canStartUsingItem($player)){
			return ItemUseResult::FAIL;
		}

		$riptide = $this->getEnchantmentLevel(VanillaEnchantments::RIPTIDE());
		if($riptide > 0){
			return RiptideAttack::start($player, $this, $riptide) ? ItemUseResult::SUCCESS : ItemUseResult::FAIL;
		}

		$location = $player->getLocation();
		$inventory = $player->getInteractionHand()->getInventory($player);
		$slot = $inventory->getHeldItemIndex();
		$original = $inventory->getItem($slot);
		$consumesItem = $player->hasFiniteResources();
		$item = clone $this;
		$item->setCount(1);
		if($consumesItem){
			$item->applyDamage(self::DAMAGE_ON_THROW);
		}
		if($item->isNull()){
			//canStartUsingItem() will normally prevent this, but it's possible the item might've been modified between
			//the start action and the release, so it's best to account for this anyway
			return ItemUseResult::FAIL;
		}
		$entity = new TridentEntity(Location::fromObject(
			$player->getEyePos(),
			$player->getWorld(),
			($location->yaw > 180 ? 360 : 0) - $location->yaw,
			-$location->pitch
		), $item, $player);
		$entity->setMotion($player->getDirectionVector()->multiply(2.5));

		if(!$entity->spawnWithLaunchEvent()){
			return ItemUseResult::FAIL;
		}
		// A launch listener may have taken the original item or switched the player's game mode.
		if(!$player->isAlive() || $player->getWorld() !== $location->getWorld() || $player->hasFiniteResources() !== $consumesItem ||
			$inventory->getHeldItemIndex() !== $slot || !$inventory->getItem($slot)->equalsExact($original)
		){
			$entity->flagForDespawn();
			return ItemUseResult::FAIL;
		}
		if($consumesItem){
			$this->pop();
		}
		$location->getWorld()->addSound($location, new TridentThrowSound());

		return ItemUseResult::SUCCESS;
	}

	public function getAttackPoints() : int{
		return 9;
	}

	/** @internal */
	public static function getImpalingDamage(Item $item, Entity $target) : float{
		$impaling = VanillaEnchantments::IMPALING();
		$level = $item->getEnchantmentLevel($impaling);
		return $level > 0 && $impaling->isApplicableTo($target) ? $impaling->getDamageBonus($level) : 0.0;
	}

	public function canStartUsingItem(Player $player) : bool{
		return $this->damage < $this->getMaxDurability() - self::DAMAGE_ON_THROW &&
			(!$this->hasEnchantment(VanillaEnchantments::RIPTIDE()) || $player->isWet());
	}

	public function onAttackEntity(Entity $victim, array &$returnedItems) : bool{
		return $this->applyDamage(1);
	}

	public function onDestroyBlock(Block $block, array &$returnedItems) : bool{
		if(!$block->getBreakInfo()->breaksInstantly()){
			return $this->applyDamage(2);
		}
		return false;
	}
}
