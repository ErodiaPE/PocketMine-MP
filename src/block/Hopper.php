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

namespace pocketmine\block;

use pocketmine\block\inventory\CrafterInventory;
use pocketmine\block\inventory\FurnaceInventory;
use pocketmine\block\tile\Hopper as TileHopper;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\block\utils\PoweredByRedstone;
use pocketmine\block\utils\PoweredByRedstoneTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\object\ItemEntity;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\Position;
use function min;

class Hopper extends Transparent implements PoweredByRedstone{
	use PoweredByRedstoneTrait;

	private int $facing = Facing::DOWN;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->facingExcept($this->facing, Facing::UP);
		$w->bool($this->powered);
	}

	public function getFacing() : int{ return $this->facing; }

	/** @return $this */
	public function setFacing(int $facing) : self{
		if($facing === Facing::UP){
			throw new \InvalidArgumentException("Hopper may not face upward");
		}
		$this->facing = $facing;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		$result = [
			AxisAlignedBB::one()->trim(Facing::UP, 6 / 16) //the empty area around the bottom is currently considered solid
		];

		foreach(Facing::HORIZONTAL as $f){ //add the frame parts around the bowl
			$result[] = AxisAlignedBB::one()->trim($f, 14 / 16);
		}
		return $result;
	}

	public function getSupportType(int $facing) : SupportType{
		return match($facing){
			Facing::UP => SupportType::FULL,
			Facing::DOWN => $this->facing === Facing::DOWN ? SupportType::CENTER : SupportType::NONE,
			default => SupportType::NONE
		};
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->facing = $face === Facing::DOWN ? Facing::DOWN : Facing::opposite($face);

		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player !== null){
			$tile = $this->position->getWorld()->getTile($this->position);
			if($tile instanceof TileHopper){ //TODO: find a way to have inventories open on click without this boilerplate in every block
				$player->setCurrentWindow($tile->getInventory());
			}
			return true;
		}
		return false;
	}

	public function onScheduledUpdate() : void{
		$tile = BlockItemOutput::getLoadedTile($this->position);
		if(!$tile instanceof TileHopper){
			return;
		}
		// Scheduled updates run before neighbour updates. A newly powered hopper must not transfer once first.
		$tile->setTransferLocked($this->powered || RedstonePower::getInput($this) > 0);
		if(!$tile->beginTransfer()){
			return;
		}

		$movedItem = false;
		try{
			$above = $this->position->getSide(Facing::UP);
			$output = $this->position->getSide($this->facing);
			$source = BlockItemOutput::getTransferInventory($above);
			$target = BlockItemOutput::getTransferInventory($output);
			$tile->watchTransferInventories($source, $target);

			$inventory = $tile->getInventory();
			if($target !== null){
				$movedItem = $this->transferOne($inventory, $target, $this->position, $output, $this->facing);
			}
			if(!$tile->isClosed()){
				$pulledItem = $source !== null ?
					$this->transferOne($source, $inventory, $above, $this->position, Facing::DOWN) :
					$this->collectItem($tile);
				$movedItem = $movedItem || $pulledItem;
			}
		}finally{
			$tile->finishTransfer($movedItem);
		}
	}

	public function hasEntityCollision() : bool{
		return !$this->powered;
	}

	public function onEntityInside(Entity $entity) : bool{
		if(!$this->powered && $entity instanceof ItemEntity && $entity->getPickupDelay() !== ItemEntity::NEVER_DESPAWN){
			$tile = BlockItemOutput::getLoadedTile($this->position);
			if($tile instanceof TileHopper){
				$tile->queueItemInIntake($entity);
			}
		}
		return true;
	}

	public function onNearbyBlockChange() : void{
		$powered = RedstonePower::getInput($this) > 0;
		if($powered !== $this->powered){
			$this->position->getWorld()->setBlock($this->position, $this->setPowered($powered));
		}
		$tile = BlockItemOutput::getLoadedTile($this->position);
		if($tile instanceof TileHopper){
			$tile->setTransferLocked($powered);
			$tile->watchTransferInventories(
				BlockItemOutput::getTransferInventory($this->position->getSide(Facing::UP)),
				BlockItemOutput::getTransferInventory($this->position->getSide($this->facing))
			);
			$tile->scheduleTransfer();
		}
	}

	private function transferOne(Inventory $source, Inventory $target, Position $from, Position $to, int $direction) : bool{
		if($source === $target || BlockItemOutput::getTransferInventory($from) !== $source || BlockItemOutput::getTransferInventory($to) !== $target){
			return false;
		}
		if($source instanceof FurnaceInventory){
			$stacks = [FurnaceInventory::SLOT_RESULT => $source->getResult()];
			$fuel = $source->getFuel();
			if($fuel->getTypeId() === ItemTypeIds::BUCKET){
				$stacks[FurnaceInventory::SLOT_FUEL] = $fuel;
			}
		}else{
			$stacks = $source->getContents();
		}
		foreach($stacks as $slot => $stack){
			if($stack->isNull()){
				continue;
			}
			$item = $stack->pop();
			if(!BlockItemOutput::canInsert($target, $item, $direction)){
				continue;
			}
			$receiver = BlockItemOutput::getLoadedTile($to);
			$startReceiverCooldown = $receiver instanceof TileHopper && $target->getContents() === [];
			$source->setItem($slot, $stack);

			// A synchronous inventory listener may have removed the destination while the source was changed.
			if(BlockItemOutput::getTransferInventory($to) !== $target || BlockItemOutput::insert($target, $item, $direction) !== []){
				$this->restoreUnmovedItem($source, $from, $slot, $item);
				return false;
			}
			if($startReceiverCooldown && !$receiver->isClosed()){
				$receiver->startTransferCooldown();
			}
			return true;
		}
		return false;
	}

	private function restoreUnmovedItem(Inventory $source, Position $position, int $slot, Item $item) : void{
		if(BlockItemOutput::getTransferInventory($position) === $source){
			$existing = $source->getItem($slot);
			if((!$source instanceof CrafterInventory || !$source->isSlotDisabled($slot)) &&
				($existing->isNull() || ($existing->canStackWith($item) && $existing->getCount() < min($source->getMaxStackSize(), $item->getMaxStackSize())))
			){
				$source->setItem($slot, $item->setCount($existing->getCount() + 1));
				return;
			}
			if(!$source instanceof FurnaceInventory && $source->addItem($item) === []){
				return;
			}
		}
		BlockItemOutput::dropAtSource($position, $item);
	}

	private function collectItem(TileHopper $tile) : bool{
		$inventory = $tile->getInventory();
		$box = AxisAlignedBB::one()->offset($this->position->x, $this->position->y, $this->position->z);
		foreach($tile->getItemsInIntake() as $entity){
			if($entity->getWorld() !== $this->position->getWorld() || !$box->intersectsWith($entity->getBoundingBox()) ||
				$entity->getPickupDelay() === ItemEntity::NEVER_DESPAWN){
				$tile->forgetItemInIntake($entity);
				continue;
			}
			$item = $entity->getItem();
			if($inventory->getAddableItemQuantity($item) <= 0){
				continue;
			}
			$count = $item->getCount();
			$remaining = 0;
			foreach($inventory->addItem($item) as $result){
				$remaining += $result->getCount();
			}
			if($remaining < $count){
				if($remaining === 0){
					$tile->forgetItemInIntake($entity);
					$entity->flagForDespawn();
				}else{
					$entity->setStackSize($remaining);
				}
				return true;
			}
		}
		return false;
	}
}
