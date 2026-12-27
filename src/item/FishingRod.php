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
use pocketmine\entity\Location;
use pocketmine\entity\projectile\FishingHook;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\sound\ThrowSound;

class FishingRod extends Durable{

	/** @var \WeakMap<Player, \WeakReference<FishingHook>>|null */
	private static ?\WeakMap $hooks = null;

	public function getMaxStackSize() : int{
		return 1;
	}

	public function getMaxDurability() : int{
		return 384;
	}

	public static function getFishingHook(Player $player) : ?FishingHook{
		$hook = (self::$hooks[$player] ?? null)?->get();
		if($hook !== null && !$hook->isUsableBy($player)){
			if(!$hook->isClosed() && !$hook->isFlaggedForDespawn()){
				$hook->flagForDespawn();
			}
			unset(self::$hooks[$player]);
			return null;
		}
		return $hook;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		return $this->onClickAir($player, $player->getDirectionVector(), $returnedItems);
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		if($this->isBroken()){
			return ItemUseResult::FAIL;
		}

		$hook = self::getFishingHook($player);
		if($hook !== null){
			$wear = $hook->reel($player);
			if($wear === null){
				return ItemUseResult::FAIL;
			}
			unset(self::$hooks[$player]);
			if($wear > 0 && $player->hasFiniteResources()){
				$this->applyDamage($wear);
			}
			return ItemUseResult::SUCCESS;
		}

		$location = $player->getLocation();
		$hook = new FishingHook(
			Location::fromObject($player->getEyePos(), $location->getWorld(), $location->yaw, $location->pitch),
			$player,
			$this->getEnchantmentLevel(VanillaEnchantments::LURE()),
			$this->getEnchantmentLevel(VanillaEnchantments::LUCK_OF_THE_SEA())
		);
		// Reserve the line before calling plugins, including reentrant item use.
		$hooks = self::$hooks ??= new \WeakMap();
		$hooks[$player] = \WeakReference::create($hook);
		$launched = false;
		try{
			$hook->setMotion($directionVector->multiply(0.8));
			$launched = $hook->launch() && $hook->isUsableBy($player);
		}finally{
			if(!$launched){
				if(($hooks[$player] ?? null)?->get() === $hook){
					unset($hooks[$player]);
				}
				if(!$hook->isClosed() && !$hook->isFlaggedForDespawn()){
					$hook->flagForDespawn();
				}
			}
		}
		if($launched){
			$location->getWorld()->addSound($location, new ThrowSound());
			return ItemUseResult::SUCCESS;
		}
		return ItemUseResult::FAIL;
	}
}
