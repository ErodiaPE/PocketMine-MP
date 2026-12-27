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

use pocketmine\block\inventory\BrewingStandInventory;
use pocketmine\block\inventory\CrafterInventory;
use pocketmine\block\inventory\FurnaceInventory;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\DecoratedPot as TileDecoratedPot;
use pocketmine\block\tile\Hopper as TileHopper;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\block\utils\CompostChance;
use pocketmine\block\utils\PoweredByRedstone;
use pocketmine\block\utils\PoweredByRedstoneTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\object\ItemEntity;
use pocketmine\event\block\BlockItemPickupEvent;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\Position;
use function count;
use function min;

class Hopper extends Transparent implements PoweredByRedstone, Waterloggable{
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
			if($tile instanceof TileHopper && $tile->canOpenWith($item->getCustomName())){ //TODO: find a way to have inventories open on click without this boilerplate in every block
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
		// Keep the Bedrock powered state for serialization. Hoppers always transfer on this server.
		if(!$tile->beginTransfer()){
			return;
		}

		$movedItem = false;
		try{
			$above = $this->position->getSide(Facing::UP);
			$output = $this->position->getSide($this->facing);
			$aboveTile = BlockItemOutput::getLoadedTile($above);
			$outputTile = BlockItemOutput::getLoadedTile($output);
			$source = BlockItemOutput::getInventory($aboveTile, hopper: true);
			$target = BlockItemOutput::getInventory($outputTile, hopper: true);
			$aboveBlock = $aboveTile === null ? $this->getSide(Facing::UP) : null;
			$allowGroundItems = !$aboveTile instanceof Container && !$aboveTile instanceof TileDecoratedPot && !$aboveBlock instanceof Composter;
			$tile->watchTransferInventories($source, $target, $allowGroundItems);

			$inventory = $tile->getInventory();
			if($outputTile instanceof TileDecoratedPot){
				$target = $outputTile;
			}elseif($this->facing === Facing::DOWN && $outputTile === null && ($below = $this->getSide(Facing::DOWN)) instanceof Composter){
				if($below->getFillLevel() === Composter::FULL_LEVEL){
					$below->onNearbyBlockChange(); // Re-arm maturation after a chunk reload.
				}elseif($below->getFillLevel() < Composter::FULL_LEVEL){
					$target = $below;
				}
			}
			if($target !== null){
				$movedItem = $this->transferOne($inventory, $target, $this->position, $output, $this->facing);
			}

			if(!$tile->isClosed() && BlockItemOutput::getLoadedTile($this->position) === $tile){
				$pulledItem = match(true){
					$source !== null => $this->transferOne($source, $inventory, $above, $this->position, Facing::DOWN),
					$aboveTile instanceof TileDecoratedPot => $this->pullFromPot($aboveTile, $inventory),
					$aboveBlock instanceof Composter => $this->pullFromComposter($inventory),
					$allowGroundItems => $this->collectItem($tile),
					default => false
				};
				$movedItem = $movedItem || $pulledItem;
			}
		}finally{
			$tile->finishTransfer($movedItem);
		}
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		if($entity instanceof ItemEntity && $entity->getPickupDelay() !== ItemEntity::NEVER_DESPAWN){
			$tile = BlockItemOutput::getLoadedTile($this->position);
			if($tile instanceof TileHopper){
				$tile->queueItemInIntake($entity);
			}
		}
		return true;
	}

	public function onNearbyBlockChange() : void{
		$tile = BlockItemOutput::getLoadedTile($this->position);
		if($tile instanceof TileHopper){
			$tile->scheduleTransfer();
		}
	}

	private function pullFromPot(TileDecoratedPot $pot, Inventory $inventory) : bool{
		if($pot->isClosed() || BlockItemOutput::getLoadedTile($pot->getPosition()) !== $pot){
			return false;
		}
		$stack = $pot->getItem();
		if($stack === null || $inventory->getAddableItemQuantity($stack) === 0){
			return false;
		}
		$item = $stack->pop();
		$pot->setItem($stack);
		$inventory->addItem($item);
		return true;
	}

	private function pullFromComposter(Inventory $inventory) : bool{
		$composter = $this->getSide(Facing::UP);
		if(!$composter instanceof Composter){
			return false;
		}
		if($composter->getFillLevel() === Composter::FULL_LEVEL){
			$composter->onNearbyBlockChange();
		}elseif($composter->getFillLevel() === Composter::READY_LEVEL && $inventory->canAddItem(VanillaItems::BONE_MEAL())){
			$item = $composter->takeBoneMeal();
			if($item !== null){
				if(BlockItemOutput::getTransferInventory($this->position, hopper: true) !== $inventory || $inventory->addItem($item) !== []){
					BlockItemOutput::dropAtSource($this->position, $item);
				}
				return true;
			}
		}
		return false;
	}

	private function transferOne(Inventory $source, Inventory|TileDecoratedPot|Composter $target, Position $from, Position $to, int $direction) : bool{
		if($source === $target || BlockItemOutput::getTransferInventory($from, hopper: true) !== $source){
			return false;
		}

		// Avoid cloning the entire source inventory on each transfer, especially double chests.
		$slots = match(true){
			$source instanceof FurnaceInventory => [FurnaceInventory::SLOT_RESULT, FurnaceInventory::SLOT_FUEL],
			$source instanceof BrewingStandInventory => [
				BrewingStandInventory::SLOT_BOTTLE_LEFT, BrewingStandInventory::SLOT_BOTTLE_MIDDLE,
				BrewingStandInventory::SLOT_BOTTLE_RIGHT, BrewingStandInventory::SLOT_INGREDIENT
			],
			default => null
		};
		for($i = 0, $size = $slots === null ? $source->getSize() : count($slots); $i < $size; ++$i){
			$slot = $slots[$i] ?? $i;
			if($source->isSlotEmpty($slot)){
				continue;
			}
			$stack = $source->getItem($slot);
			if(($source instanceof FurnaceInventory && $slot === FurnaceInventory::SLOT_FUEL && $stack->getTypeId() !== ItemTypeIds::BUCKET) ||
				($source instanceof BrewingStandInventory && $slot === BrewingStandInventory::SLOT_INGREDIENT && $stack->getTypeId() !== ItemTypeIds::GLASS_BOTTLE)){
				continue;
			}
			$item = $stack->pop();
			$canInsert = match(true){
				$target instanceof TileDecoratedPot => $target->canInsert($item),
				$target instanceof Composter => CompostChance::get($item) > 0,
				default => BlockItemOutput::canInsert($target, $item, $direction, hopper: true)
			};
			if(!$canInsert){
				continue;
			}
			$source->setItem($slot, $stack);

			// A synchronous listener may have restored the source or replaced the destination.
			$current = $source->getItem($slot);
			if($current->getCount() > $stack->getCount() && $current->canStackWith($item)){
				return false;
			}
			if(!$this->deliver($target, $to, $item, $direction)){
				$this->restoreUnmovedItem($source, $from, $slot, $item);
				return false;
			}
			return true;
		}
		return false;
	}

	private function deliver(Inventory|TileDecoratedPot|Composter $target, Position $to, Item $item, int $direction) : bool{
		if($target instanceof Composter){
			$composter = $this->getSide(Facing::DOWN);
			return $composter instanceof Composter && $composter->compost($item);
		}
		$receiver = BlockItemOutput::getLoadedTile($to);
		if($target instanceof TileDecoratedPot){
			return $receiver === $target && $target->insertOne($item);
		}
		if(BlockItemOutput::getInventory($receiver, hopper: true) !== $target){
			return false;
		}
		if($receiver instanceof TileHopper && !$receiver->isTransferring() && $receiver->getInventory()->isEmpty()){
			// Set this before inventory listeners run: the receiver may tick inside a listener.
			$receiver->startTransferCooldown();
		}
		return BlockItemOutput::insert($target, $item, $direction, hopper: true) === [];
	}

	private function restoreUnmovedItem(Inventory $source, Position $position, int $slot, Item $item) : void{
		if(BlockItemOutput::getTransferInventory($position, hopper: true) === $source){
			$existing = $source->getItem($slot);
			if((!$source instanceof CrafterInventory || !$source->isSlotDisabled($slot)) &&
				($existing->isNull() || ($existing->canStackWith($item) && $existing->getCount() < min($source->getMaxStackSize(), $item->getMaxStackSize())))
			){
				$source->setItem($slot, $item->setCount($existing->getCount() + 1));
				return;
			}
			if(!$source instanceof FurnaceInventory && !$source instanceof BrewingStandInventory && $source->addItem($item) === []){
				return;
			}
		}
		BlockItemOutput::dropAtSource($position, $item);
	}

	private function isInIntake(ItemEntity $entity, AxisAlignedBB $box) : bool{
		return $entity->getPickupDelay() !== ItemEntity::NEVER_DESPAWN &&
			$entity->getWorld() === $this->position->getWorld() && $box->intersectsWith($entity->getBoundingBox());
	}

	private function collectItem(TileHopper $tile) : bool{
		$box = null;
		foreach($tile->getItemsInIntake() as $entity){
			$box ??= AxisAlignedBB::one()->trim(Facing::DOWN, 10 / 16)->extend(Facing::UP, 1)
				->offset($this->position->x, $this->position->y, $this->position->z);
			if(!$this->isInIntake($entity, $box)){
				$tile->forgetItemInIntake($entity);
				continue;
			}
			$inventory = $tile->getInventory();
			$amount = $inventory->getAddableItemQuantity($entity->getItem());
			if($amount <= 0){
				continue;
			}
			if(!$entity->beginPickup()){
				$tile->scheduleTransfer();
				continue;
			}
			try{
				$original = clone $entity->getItem();
				$item = (clone $original)->setCount($amount);
				if(BlockItemPickupEvent::hasHandlers()){
					$event = new BlockItemPickupEvent($this, $entity, $item, $inventory);
					$event->call();
					if($tile->isClosed() || BlockItemOutput::getLoadedTile($this->position) !== $tile){
						return false;
					}
					if($event->isCancelled() || $entity->isClosed() || $entity->isFlaggedForDespawn() || !$entity->isAlive() ||
						!$this->isInIntake($entity, $box) || !$entity->getItem()->equalsExact($original)){
						$tile->scheduleTransfer();
						continue;
					}
					$item = $event->getItem();
					$inventory = $event->getInventory();
					if($inventory !== null && !$inventory->canAddItem($item)){
						continue;
					}
				}

				// Debit the entity before notifying inventory listeners. A null inventory means the
				// plugin handled the pickup, just like EntityItemPickupEvent.
				if($amount === $original->getCount()){
					$tile->forgetItemInIntake($entity);
					$entity->flagForDespawn();
				}else{
					$entity->setStackSize($original->getCount() - $amount);
				}
				if($inventory !== null){
					foreach($inventory->addItem($item) as $remaining){
						BlockItemOutput::dropAtSource($this->position, $remaining);
					}
				}
				return true;
			}finally{
				$entity->endPickup();
			}
		}
		return false;
	}
}
