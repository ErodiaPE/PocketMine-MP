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

/**
 * All Block classes are in here
 */
namespace pocketmine\block;

use pocketmine\block\tile\Shelf as TileShelf;
use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\PoweredByRedstone;
use pocketmine\block\utils\PoweredByRedstoneTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\SupportType;
use pocketmine\block\utils\WoodMaterial;
use pocketmine\block\utils\WoodTypeTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\InventoryTransaction;
use pocketmine\inventory\transaction\TransactionException;
use pocketmine\item\Item;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function array_unshift;
use function count;
use function max;
use function min;

class Shelf extends Transparent implements HorizontalFacing, PoweredByRedstone, WoodMaterial, Waterloggable{
	use FacesOppositePlacingPlayerTrait;
	use PoweredByRedstoneTrait;
	use WoodTypeTrait;

	private int $poweredShelfType = 0;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->bool($this->powered);
		$w->int(2, $this->poweredShelfType);
	}

	public function getPoweredShelfType() : int{ return $this->poweredShelfType; }

	/** @return $this */
	public function setPoweredShelfType(int $type) : self{
		if($type < 0 || $type > 3){
			throw new \InvalidArgumentException("Powered shelf type must be in range 0-3");
		}
		$this->poweredShelfType = $type;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim($this->facing, 0.5)];
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === Facing::opposite($this->facing) ? SupportType::FULL : SupportType::NONE;
	}

	public function getSlotAt(Vector3 $clickVector) : int{
		$right = Facing::rotateY($this->facing, false);
		$x = Facing::axis($right) === Axis::X ? $clickVector->x : $clickVector->z;
		return max(0, min(2, (int) (3 * (Facing::isPositive($right) ? $x : 1 - $x))));
	}

	/** @return list<Shelf> Ordered from the viewer's left to right. */
	private function getConnectedShelves() : array{
		$shelves = [$this];
		if($this->powered){
			foreach([true, false] as $left){
				$side = Facing::rotateY($this->facing, $left);
				$next = $this;
				while(count($shelves) < 3){
					$next = $next->getSide($side);
					if(!$next instanceof self || !$next->powered || $next->facing !== $this->facing || !$next->hasSameTypeId($this)){
						break;
					}
					if($left){
						array_unshift($shelves, $next);
					}else{
						$shelves[] = $next;
					}
				}
			}
		}
		return $shelves;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($face !== $this->facing || $player === null){
			return false;
		}

		$world = $this->position->getWorld();
		$hotbar = $player->getInventory();
		$shelves = $this->getConnectedShelves();
		$hotbarSlot = $this->powered ? $hotbar->getHotbarSize() - 3 * count($shelves) : $hotbar->getHeldItemIndex();
		$slots = $this->powered ? [0, 1, 2] : [$this->getSlotAt($clickVector)];
		$actions = [];
		foreach($shelves as $shelf){
			$tile = $world->getTile($shelf->position);
			if(!$tile instanceof TileShelf || !$tile->canOpenWith($item->getCustomName())){
				return false;
			}
			$inventory = $tile->getInventory();
			foreach($slots as $slot){
				$stored = $inventory->getItem($slot);
				$held = $hotbar->getItem($hotbarSlot);
				if(!$held->equalsExact($stored)){
					$actions[] = new SlotChangeAction($inventory, $slot, $stored, $held);
					$actions[] = new SlotChangeAction($hotbar, $hotbarSlot, $held, $stored);
				}
				++$hotbarSlot;
			}
		}
		if($actions === []){
			return false;
		}
		try{
			(new InventoryTransaction($player, $actions))->execute();
		}catch(TransactionException){
			return true;
		}
		foreach($shelves as $shelf){
			$world->setBlock($shelf->position, $shelf);
		}
		return true;
	}

	public function getFuelTime() : int{ return $this->woodType->isFlammable() ? 300 : 0; }

	public function getFlameEncouragement() : int{ return $this->woodType->isFlammable() ? 30 : 0; }

	public function getFlammability() : int{ return $this->woodType->isFlammable() ? 20 : 0; }

	public function onNearbyBlockChange() : void{
		$powered = RedstonePower::getInput($this) > 0;
		if($powered !== $this->powered){
			$this->position->getWorld()->setBlock($this->position, $this->setPowered($powered));
		}
	}
}
