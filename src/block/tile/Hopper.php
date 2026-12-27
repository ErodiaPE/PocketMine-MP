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

namespace pocketmine\block\tile;

use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\block\inventory\HopperInventory;
use pocketmine\entity\object\ItemEntity;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Inventory;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\world\World;
use function max;
use function min;
use function spl_object_id;

class Hopper extends Spawnable implements Container, Nameable{

	use ContainerTrait;
	use NameableTrait;

	private const TAG_TRANSFER_COOLDOWN = "TransferCooldown";
	private const TRANSFER_COOLDOWN_TICKS = 8;

	private HopperInventory $inventory;
	private CallbackInventoryListener $transferListener;
	/** @var array<int, \WeakReference<Inventory>> */
	private array $watchedInventories = [];
	/** @var array<int, \WeakReference<ItemEntity>> */
	private array $itemsInIntake = [];
	private int $nextTransferTick = 0;
	private int $scheduledTick = 0;
	private bool $transferLocked = false;
	private bool $transferring = false;
	private bool $acceptsGroundItems = true;

	public function __construct(World $world, Vector3 $pos){
		parent::__construct($world, $pos);
		$this->inventory = new HopperInventory($this->position);
		$this->transferListener = CallbackInventoryListener::onAnyChange(function(Inventory $inventory) : void{
			$this->scheduleTransfer();
		});
		$this->inventory->getListeners()->add($this->transferListener);
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$this->loadItems($nbt);
		$this->loadName($nbt);

		$cooldown = $nbt->getTag(self::TAG_TRANSFER_COOLDOWN);
		$this->nextTransferTick = $this->position->getWorld()->getServer()->getTick()
			+ ($cooldown instanceof IntTag ? max(0, min(self::TRANSFER_COOLDOWN_TICKS, $cooldown->getValue())) : 0);
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$this->saveItems($nbt);
		$this->saveName($nbt);

		$nbt->setInt(self::TAG_TRANSFER_COOLDOWN, $this->getTransferCooldown());
	}

	public function close() : void{
		if(!$this->closed){
			$this->watchTransferInventories(null, null);
			$this->itemsInIntake = [];
			$this->inventory->getListeners()->remove($this->transferListener);
			$this->inventory->removeAllViewers();

			parent::close();
		}
	}

	public function getDefaultName() : string{
		return "Hopper";
	}

	public function getInventory() : HopperInventory{
		return $this->inventory;
	}

	public function getRealInventory() : HopperInventory{
		return $this->inventory;
	}

	public function getTransferCooldown() : int{
		return max(0, $this->nextTransferTick - $this->position->getWorld()->getServer()->getTick());
	}

	/** @internal */
	public function setTransferLocked(bool $locked) : void{
		$this->transferLocked = $locked;
	}

	/** @internal */
	public function watchTransferInventories(?Inventory $source, ?Inventory $target) : void{
		$this->acceptsGroundItems = $source === null;
		if(!$this->acceptsGroundItems){
			$this->itemsInIntake = [];
		}
		$watch = [];
		foreach([$source, $target] as $inventory){
			if($inventory instanceof DoubleChestInventory){
				// Changes in either half are signalled by the underlying inventories.
				$left = $inventory->getLeftSide();
				$right = $inventory->getRightSide();
				$watch[spl_object_id($left)] = $left;
				$watch[spl_object_id($right)] = $right;
			}elseif($inventory !== null && $inventory !== $this->inventory){
				$watch[spl_object_id($inventory)] = $inventory;
			}
		}
		foreach($this->watchedInventories as $id => $reference){
			$inventory = $reference->get();
			if($inventory === null || ($watch[$id] ?? null) !== $inventory){
				$inventory?->getListeners()->remove($this->transferListener);
				unset($this->watchedInventories[$id]);
			}
		}
		foreach($watch as $id => $inventory){
			if(!isset($this->watchedInventories[$id])){
				$inventory->getListeners()->add($this->transferListener);
				$this->watchedInventories[$id] = \WeakReference::create($inventory);
			}
		}
	}

	/** @internal */
	public function scheduleTransfer() : void{
		if($this->closed || $this->transferLocked || $this->transferring || !$this->position->isValid()){
			return;
		}
		$world = $this->position->getWorld();
		$now = $world->getServer()->getTick();
		$due = max($now + 1, $this->nextTransferTick);
		if($this->scheduledTick === 0 || $this->scheduledTick > $due){
			$this->scheduledTick = $due;
			$world->scheduleDelayedBlockUpdate($this->position, $due - $now);
		}
	}

	/** @internal */
	public function beginTransfer() : bool{
		if($this->closed || $this->transferring){
			return false;
		}
		$this->scheduledTick = 0;
		if($this->transferLocked || $this->getTransferCooldown() > 0){
			$this->scheduleTransfer();
			return false;
		}
		$this->transferring = true;
		return true;
	}

	/** @internal */
	public function finishTransfer(bool $movedItem) : void{
		$this->transferring = false;
		if($movedItem && !$this->closed){
			$this->startTransferCooldown();
		}
	}

	/** @internal */
	public function startTransferCooldown() : void{
		$this->nextTransferTick = $this->position->getWorld()->getServer()->getTick() + self::TRANSFER_COOLDOWN_TICKS;
		$this->scheduleTransfer();
	}

	/** @internal */
	public function queueItemInIntake(ItemEntity $item) : void{
		if(!$this->transferLocked && $this->acceptsGroundItems && !isset($this->itemsInIntake[$id = $item->getId()])){
			$this->itemsInIntake[$id] = \WeakReference::create($item);
			$this->scheduleTransfer();
		}
	}

	/**
	 * @internal
	 * @return list<ItemEntity>
	 */
	public function getItemsInIntake() : array{
		$items = [];
		foreach($this->itemsInIntake as $id => $reference){
			$item = $reference->get();
			if($item !== null && !$item->isClosed() && !$item->isFlaggedForDespawn() && $item->isAlive()){
				$items[] = $item;
			}else{
				unset($this->itemsInIntake[$id]);
			}
		}
		return $items;
	}

	/** @internal */
	public function forgetItemInIntake(ItemEntity $item) : void{
		unset($this->itemsInIntake[$item->getId()]);
	}
}
