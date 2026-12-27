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
use pocketmine\data\bedrock\item\ItemTypeNames;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\data\bedrock\item\SavedItemStackData;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\CrossbowFirework;
use pocketmine\entity\projectile\Projectile;
use pocketmine\event\entity\EntityShootBowEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\inventory\Inventory;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\sound\CrossbowSound;
use function array_filter;
use function cos;
use function deg2rad;
use function max;
use function min;
use function mt_rand;
use function sin;

final class Crossbow extends Tool implements Releasable{
	public const TAG_CHARGED_ITEM = "chargedItem";

	private ?Item $chargedItem = null;
	/** @var \WeakMap<Player, true>|null */
	private static ?\WeakMap $firingPlayers = null;

	public function getMaxDurability() : int{
		return 465;
	}

	public function getChargeTimeTicks() : int{
		return max(1, 25 - 5 * min(5, $this->getEnchantmentLevel(VanillaEnchantments::QUICK_CHARGE())));
	}

	public function isCharged() : bool{
		return $this->chargedItem !== null;
	}

	public function getChargedItem() : ?Item{
		return $this->chargedItem !== null ? clone $this->chargedItem : null;
	}

	/** @return $this */
	public function setChargedItem(?Item $item) : self{
		if($item !== null && ($item->isNull() || (!$item instanceof Arrow && !$item instanceof FireworkRocket))){
			throw new \InvalidArgumentException("Crossbows can only be loaded with an arrow or firework rocket");
		}
		$this->chargedItem = $item !== null ? (clone $item)->setCount(1) : null;
		return $this;
	}

	/** @return array{Inventory, int, Arrow|FireworkRocket}|null */
	private function findAmmunition(Player $player) : ?array{
		$offHand = $player->getOffHandInventory();
		$offHandItem = $offHand->getItem(0);
		if($offHandItem instanceof FireworkRocket){
			return [$offHand, 0, $offHandItem];
		}
		return Arrow::findAmmunition($player);
	}

	public function canStartUsingItem(Player $player) : bool{
		return !isset(self::$firingPlayers[$player]) && $this->chargedItem === null && !$this->isBroken() && !$player->isSpectator() &&
			(!$player->hasFiniteResources() || $this->findAmmunition($player) !== null);
	}

	public function onReleaseUsing(Player $player, array &$returnedItems) : ItemUseResult{
		if(isset(self::$firingPlayers[$player]) || $this->chargedItem !== null || $this->isBroken() || $player->isSpectator() || $player->getItemUseDuration() < $this->getChargeTimeTicks()){
			return ItemUseResult::FAIL;
		}

		$finiteResources = $player->hasFiniteResources();
		$ammunition = $this->findAmmunition($player);
		if($ammunition !== null){
			[$inventory, $slot, $stack] = $ammunition;
			$loaded = $stack->pop();
		}elseif(!$finiteResources){
			$loaded = VanillaItems::ARROW();
		}else{
			return ItemUseResult::FAIL;
		}

		if($finiteResources){
			$durabilityCost = $loaded instanceof FireworkRocket ? 3 : 1;
			$this->applyDamage($this->hasEnchantment(VanillaEnchantments::MULTISHOT()) ? 3 * $durabilityCost : $durabilityCost);
			if($this->isBroken()){
				return ItemUseResult::SUCCESS;
			}
			if(isset($inventory, $slot, $stack)){
				$inventory->setItem($slot, $stack);
			}
		}
		$this->setChargedItem($loaded);

		$position = $player->getPosition();
		$sound = $this->hasEnchantment(VanillaEnchantments::QUICK_CHARGE()) ? LevelSoundEvent::CROSSBOW_QUICK_CHARGE_END : LevelSoundEvent::CROSSBOW_LOADING_END;
		$position->getWorld()->addSound($position, new CrossbowSound($sound));
		$player->getNetworkSession()->sendDataPacket(ActorEventPacket::create($player->getId(), ActorEvent::CHARGED_ITEM, 0, null));
		return ItemUseResult::SUCCESS;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		$result = $this->onClickAir($player, $player->getDirectionVector(), $returnedItems);
		if($result === ItemUseResult::NONE && $this->canStartUsingItem($player)){
			$player->setUsingItem(true);
			return ItemUseResult::SUCCESS;
		}
		return $result;
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		if(isset(self::$firingPlayers[$player]) || $player->isSpectator() || $this->isBroken()){
			return ItemUseResult::FAIL;
		}
		if($this->chargedItem === null){
			if(!$this->canStartUsingItem($player)){
				return ItemUseResult::FAIL;
			}
			$sound = $this->hasEnchantment(VanillaEnchantments::QUICK_CHARGE()) ? LevelSoundEvent::CROSSBOW_QUICK_CHARGE_START : LevelSoundEvent::CROSSBOW_LOADING_START;
			$position = $player->getPosition();
			$position->getWorld()->addSound($position, new CrossbowSound($sound));
			return ItemUseResult::NONE;
		}

		$firingPlayers = self::$firingPlayers ??= new \WeakMap();
		$firingPlayers[$player] = true;
		try{
			return $this->fire($player, $directionVector, $this->chargedItem);
		}finally{
			unset($firingPlayers[$player]);
		}
	}

	private function fire(Player $player, Vector3 $directionVector, Item $item) : ItemUseResult{
		$hand = $player->getInteractionHand();
		$inventory = $hand->getInventory($player);
		$slot = $inventory->getHeldItemIndex();
		$initialItem = $inventory->getItem($slot);
		if(!$initialItem->equalsExact($this)){
			return ItemUseResult::FAIL;
		}
		$location = $player->getLocation();
		$world = $location->getWorld();
		$gameMode = $player->getGamemode();
		$canFire = static fn() : bool => !$player->isClosed() &&
			$player->getWorld() === $world &&
			$player->getGamemode() === $gameMode &&
			$inventory->getHeldItemIndex() === $slot &&
			$initialItem->equalsExact($inventory->getItem($slot));
		$firedBow = clone $this;
		$projectiles = [];
		try{
			foreach($this->createVolley($player, $directionVector, $item, $location) as [$projectile, $force]){
				$id = $projectile->getId();
				$projectiles[$id] = $projectile;
				$shoot = new EntityShootBowEvent($player, $firedBow, $projectile, $force, $hand);
				try{
					$shoot->call();
				}finally{
					$projectile = $shoot->getProjectile();
					unset($projectiles[$id]);
					$projectiles[$projectile->getId()] = $projectile;
				}
				if($shoot->isCancelled() || !$canFire()){
					self::discardProjectile($projectile);
				}elseif(!$projectile->isClosed() && !$projectile->isFlaggedForDespawn()){
					$projectile->setMotion($projectile->getMotion()->multiply($shoot->getForce()));
					if($projectile instanceof Projectile && $canFire()){
						$launch = new ProjectileLaunchEvent($projectile);
						$launch->call();
						if($launch->isCancelled()){
							self::discardProjectile($projectile);
						}
					}
				}
				if(!$canFire()){
					return ItemUseResult::FAIL;
				}
			}

			$ready = array_filter($projectiles, static fn(Entity $entity) => !$entity->isClosed() && !$entity->isFlaggedForDespawn());
			if($ready === []){
				return ItemUseResult::FAIL;
			}

			// Commit to the original slot before exposing the volley. Leave the action's copy unchanged
			// so Player::returnItemsFromAction() cannot write this discharge to a different held slot.
			$firedBow->setChargedItem(null);
			$inventory->setItem($slot, $firedBow);
			foreach($ready as $projectile){
				if(!$projectile->isClosed() && !$projectile->isFlaggedForDespawn()){
					$projectile->spawnToAll();
				}
				unset($projectiles[$projectile->getId()]);
			}
		}finally{
			foreach($projectiles as $projectile){
				self::discardProjectile($projectile);
			}
		}

		$world->addSound($location, new CrossbowSound(LevelSoundEvent::CROSSBOW_SHOOT));
		return ItemUseResult::SUCCESS;
	}

	private static function discardProjectile(Entity $projectile) : void{
		if(!$projectile->isClosed() && !$projectile->isFlaggedForDespawn()){
			$projectile->flagForDespawn();
		}
	}

	/** @return \Generator<int, array{Projectile, float}, void, void> */
	private function createVolley(Player $player, Vector3 $directionVector, Item $item, Location $location) : \Generator{
		$spawnLocation = Location::fromObject(
			$player->getEyePos(),
			$location->getWorld(),
			($location->yaw > 180 ? 360 : 0) - $location->yaw,
			-$location->pitch
		);

		$yaw = deg2rad($location->yaw);
		$right = new Vector3(cos($yaw), 0, sin($yaw));
		$angles = $this->hasEnchantment(VanillaEnchantments::MULTISHOT()) ? [0, -10, 10] : [0];
		$piercing = $this->getEnchantmentLevel(VanillaEnchantments::PIERCING());
		foreach($angles as $angle){
			$spread = deg2rad($angle);
			$direction = $directionVector->multiply(cos($spread))->addVector($right->multiply(sin($spread)));
			if($item instanceof FireworkRocket){
				$flightTime = ($item->getFlightTimeMultiplier() + 1) * 10 + mt_rand(0, 12);
				$projectile = new CrossbowFirework($spawnLocation, $player, $flightTime, $item->getExplosions());
				$force = 1.6;
			}else{
				$arrow = new ArrowEntity($spawnLocation, $player, true);
				if($item instanceof Arrow){
					$arrow->setPotionType($item->getPotionType());
				}
				$arrow->setPiercingLevel($piercing);
				if($angle !== 0 || !$player->hasFiniteResources()){
					$arrow->setPickupMode(ArrowEntity::PICKUP_CREATIVE);
				}
				$projectile = $arrow;
				$force = 3.15;
			}
			$projectile->setMotion($direction);
			yield [$projectile, $force];
		}
	}

	protected function deserializeCompoundTag(CompoundTag $tag) : void{
		parent::deserializeCompoundTag($tag);
		$this->chargedItem = null;
		$charged = $tag->getTag(self::TAG_CHARGED_ITEM);
		if($charged instanceof CompoundTag &&
			($name = $charged->getTag(SavedItemData::TAG_NAME)) instanceof StringTag &&
			($name->getValue() === ItemTypeNames::ARROW || $name->getValue() === ItemTypeNames::FIREWORK_ROCKET) &&
			($count = $charged->getTag(SavedItemStackData::TAG_COUNT)) instanceof ByteTag &&
			$count->getValue() > 0
		){
			// Only deserialize supported ammunition. An item nested inside the crossbow cannot be another crossbow.
			$item = Item::nbtDeserialize($charged);
			if(!$item->isNull() && ($item instanceof Arrow || $item instanceof FireworkRocket)){
				$this->setChargedItem($item);
			}
		}
	}

	protected function serializeCompoundTag(CompoundTag $tag) : void{
		parent::serializeCompoundTag($tag);
		if($this->chargedItem !== null){
			$tag->setTag(self::TAG_CHARGED_ITEM, $this->chargedItem->nbtSerialize());
		}else{
			$tag->removeTag(self::TAG_CHARGED_ITEM);
		}
	}
}
