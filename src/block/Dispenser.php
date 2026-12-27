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

use pocketmine\block\tile\Dispenser as TileDispenser;
use pocketmine\block\utils\AnyFacing;
use pocketmine\block\utils\AnyFacingTrait;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\block\utils\PlayerLookFacingTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\Egg as EggEntity;
use pocketmine\entity\projectile\Snowball as SnowballEntity;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\item\Arrow;
use pocketmine\item\Egg;
use pocketmine\item\Item;
use pocketmine\item\Snowball;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function array_rand;
use function min;

class Dispenser extends Opaque implements AnyFacing{
	use AnyFacingTrait;
	use PlayerLookFacingTrait;

	protected bool $triggered = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->facing($this->facing);
		$w->bool($this->triggered);
	}

	public function isTriggered() : bool{ return $this->triggered; }

	/** @return $this */
	public function setTriggered(bool $triggered) : self{
		$this->triggered = $triggered;
		return $this;
	}

	public function onRedstoneUpdate(int $power) : void{
		$powered = $power > 0;
		if($this->triggered === $powered){
			return;
		}

		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if($powered && $tile instanceof TileDispenser){
			$tile->queueRedstonePulse(4);
		}
		$world->setBlock($this->position, $this->setTriggered($powered));
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDispenser){
			return;
		}

		$inventory = $tile->getInventory();
		for($pulses = $tile->takeDueRedstonePulses($world->getServer()->getTick()); $pulses > 0 && !$tile->isClosed(); --$pulses){
			if(!BlockItemOutput::isAvailable($this->position->getSide($this->facing))){
				break;
			}
			$contents = $inventory->getContents();
			if($contents === []){
				break;
			}
			$slot = array_rand($contents);
			$stack = $contents[$slot];
			$item = $stack->pop();
			$inventory->setItem($slot, $stack);
			if(!$this->dispense($item)){
				$current = $inventory->getItem($slot);
				if(!$tile->isClosed() && ($current->isNull() || ($current->canStackWith($item) &&
					$current->getCount() < min($inventory->getMaxStackSize(), $item->getMaxStackSize())))){
					$inventory->setItem($slot, $item->setCount($current->getCount() + 1));
				}elseif($tile->isClosed() || $inventory->addItem($item) !== []){
					// The original slot may have changed, and the destination may have become unavailable.
					BlockItemOutput::dropAtSource($this->position, $item);
				}
			}
		}
	}

	protected function dispense(Item $item) : bool{
		$createProjectile = match(true){
			// The native arrow cannot retain potion effects or return custom item data on pickup.
			$item instanceof Arrow && $item->getPotionType() === null && !$item->hasNamedTag() =>
				static fn(Location $location) => new ArrowEntity($location, null, false),
			$item instanceof Snowball => static fn(Location $location) => new SnowballEntity($location, null),
			$item instanceof Egg => static fn(Location $location) => new EggEntity($location, null),
			default => null
		};
		if($createProjectile === null){
			return BlockItemOutput::eject($this->position, $this->facing, $item);
		}
		if(!$this->position->isValid()){
			return false;
		}
		$destination = $this->position->getSide($this->facing);
		if(!BlockItemOutput::isAvailable($destination)){
			return false;
		}

		[$x, $y, $z] = Facing::OFFSET[$this->facing];
		$direction = new Vector3($x, $y, $z);
		[$yaw, $pitch] = match($this->facing){
			Facing::DOWN => [0, 90],
			Facing::UP => [0, -90],
			Facing::NORTH => [180, 0],
			Facing::SOUTH => [0, 0],
			Facing::WEST => [90, 0],
			Facing::EAST => [270, 0],
			default => throw new \LogicException("Invalid dispenser facing")
		};
		$location = Location::fromObject(
			$this->position->add(0.5, 0.5, 0.5)->addVector($direction->multiply(0.75)),
			$this->position->getWorld(),
			$yaw,
			$pitch
		);
		$projectile = $createProjectile($location);
		$projectile->setMotion($direction->multiply($projectile instanceof ArrowEntity ? 1.1 : 1.5));

		$event = new ProjectileLaunchEvent($projectile);
		$event->call();
		if($event->isCancelled() || $projectile->isClosed() || $projectile->isFlaggedForDespawn() || !$projectile->isAlive() ||
			!BlockItemOutput::isAvailable($destination) || !BlockItemOutput::isAvailable($projectile->getPosition())
		){
			$projectile->close();
			return false;
		}
		$projectile->spawnToAll();
		return true;
	}

	public function onNearbyBlockChange() : void{
		$this->onRedstoneUpdate(RedstonePower::getInput($this));
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($player !== null){
			$this->facing = Facing::opposite($this->getLookFacing($player));
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player !== null){
			$tile = $this->position->getWorld()->getTile($this->position);
			if($tile instanceof TileDispenser && $tile->canOpenWith($item->getCustomName())){
				$player->setCurrentWindow($tile->getInventory());
			}
		}
		return true;
	}
}
