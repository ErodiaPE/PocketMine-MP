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
use function count;
use function max;
use function min;
use function spl_object_id;

class Hopper extends Spawnable implements Container, Nameable{

	use ContainerTrait;
	use NameableTrait;

	public const TRANSFER_COOLDOWN_TICKS = 8;
	private const TAG_TRANSFER_COOLDOWN = "TransferCooldown";

	private HopperInventory $inventory;
	private CallbackInventoryListener $transferListener;
	/** @var array<int, \WeakReference<Inventory>> */
	private array $watchedInventories = [];
	/** @var \WeakMap<ItemEntity, true>|null */
	private ?\WeakMap $itemsInIntake = null;
	private int $nextTransferTick = 0;
	private int $scheduledTick = 0;
	private bool $transferring = false;
	private bool $wakeRequested = false;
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
			$this->itemsInIntake = null;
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

	private function isWatching(Inventory $inventory) : bool{
		$reference = $this->watchedInventories[spl_object_id($inventory)] ?? null;
		return $reference?->get() === $inventory;
	}

	/** @internal */
	public function watchTransferInventories(?Inventory $source, ?Inventory $target, bool $allowGroundItems = true) : void{
		$this->acceptsGroundItems = $allowGroundItems && $source === null;
		if(!$this->acceptsGroundItems){
			$this->itemsInIntake = null;
		}
		if(count($this->watchedInventories) === (int) ($source !== null) + (int) ($target !== null) &&
			($source === null || $this->isWatching($source)) && ($target === null || $this->isWatching($target))){
			return;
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
	public function scheduleTransfer(int $minimumDelay = 1) : void{
		if($this->transferring){
			$this->wakeRequested = true;
			return;
		}
		if($this->closed || !$this->position->isValid()){
			return;
		}
		$world = $this->position->getWorld();
		$now = $world->getServer()->getTick();
		if($this->scheduledTick > $now){
			return;
		}
		$delay = $this->nextTransferTick > $now ? $this->nextTransferTick - $now : max($minimumDelay, $world->getHopperWakeDelay($now));
		$this->scheduledTick = $now + $delay;
		$world->scheduleDelayedBlockUpdate($this->position, $delay);
	}

	/** @internal */
	public function beginTransfer() : bool{
		if($this->closed || $this->transferring){
			return false;
		}
		$this->scheduledTick = 0;
		if($this->getTransferCooldown() > 0){
			$this->scheduleTransfer();
			return false;
		}
		$this->wakeRequested = false;
		$this->transferring = true;
		return true;
	}

	/** @internal */
	public function isTransferring() : bool{
		return $this->transferring;
	}

	/** @internal */
	public function finishTransfer(bool $movedItem) : void{
		$this->transferring = false;
		if($movedItem && !$this->closed){
			$this->startTransferCooldown();
		}elseif($this->wakeRequested){
			// A plugin may have changed an inventory during an aborted transfer.
			$this->scheduleTransfer(self::TRANSFER_COOLDOWN_TICKS);
		}
	}

	/** @internal */
	public function startTransferCooldown() : void{
		$this->nextTransferTick = $this->position->getWorld()->getServer()->getTick() + self::TRANSFER_COOLDOWN_TICKS;
		$this->scheduleTransfer();
	}

	/** @internal */
	public function queueItemInIntake(ItemEntity $item) : void{
		if(!$this->closed && $this->acceptsGroundItems && !isset($this->itemsInIntake[$item])){
			$this->itemsInIntake ??= new \WeakMap();
			$this->itemsInIntake[$item] = true;
			$this->scheduleTransfer();
		}
	}

	/**
	 * @internal
	 * @return \Generator<int, ItemEntity, void, void>
	 */
	public function getItemsInIntake() : \Generator{
		if($this->itemsInIntake !== null){
			foreach($this->itemsInIntake as $item => $_){
				if(!$item->isClosed() && !$item->isFlaggedForDespawn() && $item->isAlive()){
					yield $item;
				}else{
					unset($this->itemsInIntake[$item]);
				}
			}
		}
	}

	/** @internal */
	public function forgetItemInIntake(ItemEntity $item) : void{
		unset($this->itemsInIntake[$item]);
	}
}
