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
use pocketmine\block\inventory\ChestInventory;
use pocketmine\block\inventory\CrafterInventory;
use pocketmine\block\inventory\DispenserInventory;
use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\block\inventory\FurnaceInventory;
use pocketmine\block\inventory\HopperInventory;
use pocketmine\block\inventory\ShulkerBoxInventory;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Tile;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\Position;
use function min;

/** @internal */
final class BlockItemOutput{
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

	public static function getInventory(?Tile $tile) : ?Inventory{
		if(!$tile instanceof Container){
			return null;
		}
		$inventory = $tile->getInventory();
		return self::supportsInventory($inventory) ? $inventory : null;
	}

	public static function getTransferInventory(Position $position) : ?Inventory{
		return self::getInventory(self::getLoadedTile($position));
	}

	private static function supportsInventory(Inventory $inventory) : bool{
		return $inventory instanceof HopperInventory || $inventory instanceof FurnaceInventory ||
			$inventory instanceof ChestInventory || $inventory instanceof DoubleChestInventory ||
			$inventory instanceof BarrelInventory || $inventory instanceof ShulkerBoxInventory ||
			$inventory instanceof DispenserInventory || $inventory instanceof CrafterInventory;
	}

	private static function getFurnaceSlot(Item $item, int $facing) : ?int{
		return match(true){
			$facing === Facing::DOWN => FurnaceInventory::SLOT_INPUT,
			$facing !== Facing::UP && $item->getFuelTime() > 0 => FurnaceInventory::SLOT_FUEL,
			default => null
		};
	}

	private static function getSlotCapacity(FurnaceInventory $target, Item $item, Item $existing) : int{
		return !$existing->isNull() && !$existing->canStackWith($item) ? 0 :
			min($target->getMaxStackSize(), $item->getMaxStackSize()) - $existing->getCount();
	}

	public static function canInsert(Inventory $target, Item $item, int $facing) : bool{
		if($item->isNull() || !self::supportsInventory($target)){
			return false;
		}
		if(!$target instanceof FurnaceInventory){
			return $target->getAddableItemQuantity($item) > 0;
		}
		$slot = self::getFurnaceSlot($item, $facing);
		return $slot !== null && self::getSlotCapacity($target, $item, $target->getItem($slot)) > 0;
	}

	/** @return Item[] Items that could not be inserted */
	public static function insert(Inventory $target, Item $item, int $facing) : array{
		if($item->isNull()){
			return [];
		}
		if(!self::supportsInventory($target)){
			return [$item];
		}
		if(!$target instanceof FurnaceInventory){
			return $target->addItem($item);
		}

		// Insertion from above feeds the input; insertion from the sides feeds fuel.
		$slot = self::getFurnaceSlot($item, $facing);
		if($slot === null){
			return [$item];
		}
		$existing = $target->getItem($slot);
		$amount = min($item->getCount(), self::getSlotCapacity($target, $item, $existing));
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
