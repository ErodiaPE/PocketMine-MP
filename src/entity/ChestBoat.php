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

namespace pocketmine\entity;

use pocketmine\data\bedrock\item\SavedItemStackData;
use pocketmine\inventory\ChestBoatInventory;
use pocketmine\inventory\InventoryHolder;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\UnexpectedTagTypeException;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;

class ChestBoat extends Boat implements InventoryHolder{
	private const TAG_ITEMS = "Items";
	private const MAX_INVENTORY_DISTANCE = 8;

	private ChestBoatInventory $inventory;
	private bool $disposing = false;

	public static function getNetworkTypeId() : string{ return EntityIds::CHEST_BOAT; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->inventory = new ChestBoatInventory($this);
		try{
			$items = $nbt->getListTag(self::TAG_ITEMS, CompoundTag::class);
		}catch(UnexpectedTagTypeException){
			return;
		}
		if($items === null){
			return;
		}
		$contents = [];
		foreach($items as $itemTag){
			$slot = $itemTag->getTag(SavedItemStackData::TAG_SLOT);
			if($slot instanceof ByteTag && $this->inventory->slotExists($slot->getValue())){
				$contents[$slot->getValue()] = Item::safeNbtDeserialize($itemTag, "Chest boat at " . $this->getPosition() . " slot " . $slot->getValue());
			}
		}
		$this->inventory->setContents($contents);
	}

	public function saveNBT() : CompoundTag{
		$items = [];
		foreach($this->inventory->getContents() as $slot => $item){
			$items[] = $item->nbtSerialize($slot);
		}
		return parent::saveNBT()->setTag(self::TAG_ITEMS, new ListTag($items, NBT::TAG_Compound));
	}

	public function getInventory() : ChestBoatInventory{
		return $this->inventory;
	}

	/** @internal */
	public function canAccessInventory(Player $player) : bool{
		return !$this->disposing && !$this->isClosed() && !$this->isFlaggedForDespawn() && $this->isAlive() &&
			$player->isConnected() && $player->isAlive() && !$player->isSpectator() &&
			$player->getWorld() === $this->getWorld() &&
			$player->getEyePos()->distanceSquared($this->location) <= self::MAX_INVENTORY_DISTANCE ** 2;
	}

	public function openInventory(Player $player) : bool{
		if(!$this->canAccessInventory($player) ||
			($player->getVehicle() !== $this && !$player->canInteract($this->location, self::MAX_INVENTORY_DISTANCE))){
			return false;
		}
		if(!$player->setCurrentWindow($this->inventory)){
			return false;
		}
		if(!$this->canAccessInventory($player)){
			$player->removeCurrentWindow();
			return false;
		}
		$this->scheduleUpdate();
		return true;
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		return $player->isSneaking() ? $this->openInventory($player) : parent::onInteract($player, $clickPos);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$updated = parent::entityBaseTick($tickDiff);
		foreach($this->inventory->getViewers() as $viewer){
			if(!$this->canAccessInventory($viewer)){
				$viewer->removeCurrentWindow();
			}
		}
		return $updated || $this->inventory->getViewers() !== [];
	}

	protected function onDeath() : void{
		$this->inventory->removeAllViewers();
		$contents = $this->inventory->getContents();
		$this->inventory->clearAll();
		foreach($contents as $item){
			$this->getWorld()->dropItem($this->location, $item);
		}
		parent::onDeath();
	}

	protected function onDispose() : void{
		$this->disposing = true;
		$this->inventory->removeAllViewers();
		parent::onDispose();
	}
}
