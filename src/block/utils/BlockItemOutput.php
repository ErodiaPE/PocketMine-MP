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

namespace pocketmine\block\utils;

use pocketmine\block\inventory\BarrelInventory;
use pocketmine\block\inventory\BrewingStandInventory;
use pocketmine\block\inventory\ChestInventory;
use pocketmine\block\inventory\CrafterInventory;
use pocketmine\block\inventory\DispenserInventory;
use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\block\inventory\FurnaceInventory;
use pocketmine\block\inventory\HopperInventory;
use pocketmine\block\inventory\ShulkerBoxInventory;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Tile;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\RecipeIngredient;
use pocketmine\data\bedrock\item\ItemTypeSerializeException;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\Position;
use function array_merge;
use function count;
use function min;

/** @internal */
final class BlockItemOutput{
	/** @var \WeakMap<CraftingManager, array{recipeCount: int, exact: array<int, list<ExactRecipeIngredient>>, other: list<RecipeIngredient>}>|null */
	private static ?\WeakMap $brewingIngredients = null;

	public static function isAvailable(Position $position) : bool{
		if(!$position->isValid()){
			return false;
		}
		$world = $position->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		return $world->isInWorld($x, $y, $z) && $world->isInLoadedTerrain($position);
	}

	public static function getLoadedTile(Position $position) : ?Tile{
		if(!self::isAvailable($position)){
			return null;
		}
		$tile = $position->getWorld()->getTileAt($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		return $tile !== null && !$tile->isClosed() ? $tile : null;
	}

	public static function getInventory(?Tile $tile, bool $hopper = false) : ?Inventory{
		if(!$tile instanceof Container){
			return null;
		}
		$inventory = $tile->getInventory();
		return self::supportsInventory($inventory, $hopper) ? $inventory : null;
	}

	public static function getTransferInventory(Position $position, bool $hopper = false) : ?Inventory{
		return self::getInventory(self::getLoadedTile($position), $hopper);
	}

	private static function supportsInventory(Inventory $inventory, bool $hopper) : bool{
		return $inventory instanceof HopperInventory || $inventory instanceof FurnaceInventory ||
			$inventory instanceof ChestInventory || $inventory instanceof DoubleChestInventory ||
			$inventory instanceof BarrelInventory || $inventory instanceof ShulkerBoxInventory ||
			$inventory instanceof DispenserInventory || $inventory instanceof CrafterInventory ||
			($hopper && $inventory instanceof BrewingStandInventory);
	}

	private static function getFurnaceSlot(Item $item, int $facing) : ?int{
		return match(true){
			$facing === Facing::DOWN => FurnaceInventory::SLOT_INPUT,
			$facing !== Facing::UP && $item->getFuelTime() > 0 => FurnaceInventory::SLOT_FUEL,
			default => null
		};
	}

	private static function isBrewingIngredient(BrewingStandInventory $target, Item $item) : bool{
		$manager = $target->getHolder()->getWorld()->getServer()->getCraftingManager();
		$typeRecipes = $manager->getPotionTypeRecipes();
		$containerRecipes = $manager->getPotionContainerChangeRecipes();
		$recipeCount = count($typeRecipes) + count($containerRecipes);
		self::$brewingIngredients ??= new \WeakMap();
		$cached = self::$brewingIngredients[$manager] ?? null;
		// Brewing recipes can be registered after the first transfer. Registration only appends recipes.
		if($cached === null || $cached["recipeCount"] !== $recipeCount){
			$exact = [];
			$other = [];
			foreach(array_merge($typeRecipes, $containerRecipes) as $recipe){
				$ingredient = $recipe->getIngredient();
				if($ingredient instanceof ExactRecipeIngredient){
					$exact[$ingredient->getItem()->getStateId()][] = $ingredient;
				}else{
					$other[] = $ingredient;
				}
			}
			self::$brewingIngredients[$manager] = $cached = ["recipeCount" => $recipeCount, "exact" => $exact, "other" => $other];
		}

		foreach($cached["exact"][$item->getStateId()] ?? [] as $ingredient){
			if($ingredient->accepts($item)){
				return true;
			}
		}
		foreach($cached["other"] as $ingredient){
			try{
				if($ingredient->accepts($item)){
					return true;
				}
			}catch(ItemTypeSerializeException){
				// Wildcard recipes cannot match an item with no Bedrock serializer.
			}
		}
		return false;
	}

	private static function getBrewingStandSlot(BrewingStandInventory $target, Item $item, int $facing) : ?int{
		if($facing === Facing::DOWN){
			return self::isBrewingIngredient($target, $item) ? BrewingStandInventory::SLOT_INGREDIENT : null;
		}
		if($facing === Facing::UP){
			return null;
		}
		switch($item->getTypeId()){
			case ItemTypeIds::BLAZE_POWDER:
				return BrewingStandInventory::SLOT_FUEL;
			case ItemTypeIds::GLASS_BOTTLE:
			case ItemTypeIds::POTION:
			case ItemTypeIds::SPLASH_POTION:
			case ItemTypeIds::LINGERING_POTION:
				foreach([BrewingStandInventory::SLOT_BOTTLE_LEFT, BrewingStandInventory::SLOT_BOTTLE_MIDDLE, BrewingStandInventory::SLOT_BOTTLE_RIGHT] as $slot){
					if($target->isSlotEmpty($slot)){
						return $slot;
					}
				}
		}
		return null;
	}

	private static function getSlotCapacity(Inventory $target, Item $item, Item $existing, int $slot) : int{
		if($target instanceof BrewingStandInventory && $slot !== BrewingStandInventory::SLOT_INGREDIENT && $slot !== BrewingStandInventory::SLOT_FUEL){
			return $existing->isNull() ? 1 : 0;
		}
		return !$existing->isNull() && !$existing->canStackWith($item) ? 0 :
			min($target->getMaxStackSize(), $item->getMaxStackSize()) - $existing->getCount();
	}

	public static function canInsert(Inventory $target, Item $item, int $facing, bool $hopper = false) : bool{
		if($item->isNull() || !self::supportsInventory($target, $hopper)){
			return false;
		}
		if($hopper && $target instanceof ShulkerBoxInventory){
			return $target->canAddItem($item->getCount() === 1 ? $item : (clone $item)->setCount(1));
		}
		if($target instanceof FurnaceInventory){
			$slot = self::getFurnaceSlot($item, $facing);
		}elseif($target instanceof BrewingStandInventory){
			$slot = self::getBrewingStandSlot($target, $item, $facing);
		}else{
			return $target->getAddableItemQuantity($item) > 0;
		}
		return $slot !== null && self::getSlotCapacity($target, $item, $target->getItem($slot), $slot) > 0;
	}

	/** @return Item[] Items that could not be inserted */
	public static function insert(Inventory $target, Item $item, int $facing, bool $hopper = false) : array{
		if($item->isNull()){
			return [];
		}
		if(!self::supportsInventory($target, $hopper) || ($hopper && $target instanceof ShulkerBoxInventory && !self::canInsert($target, $item, $facing, $hopper))){
			return [$item];
		}
		if($target instanceof FurnaceInventory){
			// Insertion from above feeds the input; insertion from the sides feeds fuel.
			$slot = self::getFurnaceSlot($item, $facing);
		}elseif($target instanceof BrewingStandInventory){
			$slot = self::getBrewingStandSlot($target, $item, $facing);
		}else{
			return $target->addItem($item);
		}
		if($slot === null){
			return [$item];
		}
		$existing = $target->getItem($slot);
		$amount = min($item->getCount(), self::getSlotCapacity($target, $item, $existing, $slot));
		if($amount <= 0){
			return [$item];
		}
		$remaining = clone $item;
		$target->setItem($slot, (clone $item)->setCount($existing->getCount() + $amount));
		$remaining->setCount($remaining->getCount() - $amount);
		return $remaining->isNull() ? [] : [$remaining];
	}

	public static function eject(Position $source, int $facing, Item $item) : bool{
		if(!$source->isValid() || !self::isAvailable($source->getSide($facing))){
			return false;
		}
		[$x, $y, $z] = Facing::OFFSET[$facing];
		$direction = new Vector3($x, $y, $z);
		$position = $source->add(0.5, 0.5, 0.5)->addVector($direction->multiply(0.7));
		$source->getWorld()->dropItem($position, $item, $direction->multiply(0.2)->add(0, 0.05, 0));
		return true;
	}

	public static function dropAtSource(Position $source, Item $item) : void{
		if(self::isAvailable($source)){
			$source->getWorld()->dropItem($source->add(0.5, 0.5, 0.5), $item);
		}
	}
}
