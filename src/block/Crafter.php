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

use pocketmine\block\tile\Crafter as TileCrafter;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\block\utils\CrafterOrientation;
use pocketmine\block\utils\PlayerLookFacingTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;

class Crafter extends Opaque{
	use PlayerLookFacingTrait;

	private CrafterOrientation $orientation = CrafterOrientation::NORTH_UP;
	private bool $crafting = false;
	private bool $triggered = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->enum($this->orientation);
		$w->bool($this->crafting);
		$w->bool($this->triggered);
	}

	public function getOrientation() : CrafterOrientation{ return $this->orientation; }

	/** @return $this */
	public function setOrientation(CrafterOrientation $orientation) : self{
		$this->orientation = $orientation;
		return $this;
	}

	public function isCrafting() : bool{ return $this->crafting; }

	/** @return $this */
	public function setCrafting(bool $crafting) : self{
		$this->crafting = $crafting;
		return $this;
	}

	public function isTriggered() : bool{ return $this->triggered; }

	/** @return $this */
	public function setTriggered(bool $triggered) : self{
		$this->triggered = $triggered;
		return $this;
	}

	public function onRedstoneUpdate(int $power) : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		$powered = $power > 0;
		$crafting = $this->crafting && $tile instanceof TileCrafter && $tile->isCraftingAt($world->getServer()->getTick());
		if($this->triggered === $powered && $this->crafting === $crafting){
			return;
		}
		if($powered && !$this->triggered && $tile instanceof TileCrafter){
			$tile->queueRedstonePulse(4);
		}
		$world->setBlock($this->position, $this->setTriggered($powered)->setCrafting($crafting));
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileCrafter){
			return;
		}

		$server = $world->getServer();
		$tick = $server->getTick();
		$facing = match($this->orientation){
			CrafterOrientation::DOWN_EAST, CrafterOrientation::DOWN_NORTH, CrafterOrientation::DOWN_SOUTH, CrafterOrientation::DOWN_WEST => Facing::DOWN,
			CrafterOrientation::UP_EAST, CrafterOrientation::UP_NORTH, CrafterOrientation::UP_SOUTH, CrafterOrientation::UP_WEST => Facing::UP,
			CrafterOrientation::WEST_UP => Facing::WEST,
			CrafterOrientation::EAST_UP => Facing::EAST,
			CrafterOrientation::NORTH_UP => Facing::NORTH,
			CrafterOrientation::SOUTH_UP => Facing::SOUTH,
		};
		$output = $this->position->getSide($facing);
		for($pulses = $tile->takeDueRedstonePulses($tick); $pulses > 0 && !$tile->isClosed(); --$pulses){
			if(!BlockItemOutput::isAvailable($output)){
				break;
			}
			$results = $tile->getInventory()->craftOnce($server->getCraftingManager());
			if($results === []){
				break;
			}
			$tile->startCraftingAnimation($tick);
			foreach($results as $item){
				$target = BlockItemOutput::getTransferInventory($output);
				$leftovers = $target !== null ? BlockItemOutput::insert($target, $item, $facing) : [$item];
				foreach($leftovers as $leftover){
					if(!BlockItemOutput::eject($this->position, $facing, $leftover)){
						BlockItemOutput::dropAtSource($this->position, $leftover);
					}
				}
			}
		}

		$tile->scheduleCraftingAnimationEnd($tick);
		$crafting = $tile->isCraftingAt($tick);
		if(!$tile->isClosed() && $this->crafting !== $crafting){
			// A container listener can change the power while the craft is being delivered.
			$current = $world->getBlock($this->position);
			if($current instanceof self){
				$world->setBlock($this->position, $current->setCrafting($crafting));
			}
		}
	}

	public function onNearbyBlockChange() : void{
		$this->onRedstoneUpdate(RedstonePower::getInput($this));
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($player !== null){
			$front = Facing::opposite($this->getLookFacing($player));
			//the top is only used when the front is vertical
			$top = $front === Facing::DOWN ? Facing::opposite($player->getHorizontalFacing()) : $player->getHorizontalFacing();
			$this->orientation = CrafterOrientation::fromFacings($front, $top);
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player !== null){
			$tile = $this->position->getWorld()->getTile($this->position);
			if($tile instanceof TileCrafter && $tile->canOpenWith($item->getCustomName())){
				$player->setCurrentWindow($tile->getInventory());
			}
		}
		return true;
	}
}
