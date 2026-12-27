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

use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function count;

class Tripwire extends Flowable implements FlowingWaterloggable{
	protected bool $triggered = false;
	protected bool $suspended = false; //unclear usage, makes hitbox bigger if set
	protected bool $connected = false;
	protected bool $disarmed = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->triggered);
		$w->bool($this->suspended);
		$w->bool($this->connected);
		$w->bool($this->disarmed);
	}

	public function isTriggered() : bool{ return $this->triggered; }

	/** @return $this */
	public function setTriggered(bool $triggered) : self{
		$this->triggered = $triggered;
		return $this;
	}

	public function isSuspended() : bool{ return $this->suspended; }

	/** @return $this */
	public function setSuspended(bool $suspended) : self{
		$this->suspended = $suspended;
		return $this;
	}

	public function isConnected() : bool{ return $this->connected; }

	/** @return $this */
	public function setConnected(bool $connected) : self{
		$this->connected = $connected;
		return $this;
	}

	public function isDisarmed() : bool{ return $this->disarmed; }

	/** @return $this */
	public function setDisarmed(bool $disarmed) : self{
		$this->disarmed = $disarmed;
		return $this;
	}

	public function asItem() : Item{
		return VanillaItems::STRING();
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->suspended = true;
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onPostPlace() : void{
		$this->onNearbyBlockChange();
	}

	public function onNearbyBlockChange() : void{
		$this->updateConnection();
		foreach(Facing::HORIZONTAL as $face){
			$wires = [];
			self::scanLine($this, $face, $wires)?->updateLine();
		}
		if($this->triggered){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 10);
		}
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	private function getTriggerBox() : AxisAlignedBB{
		$minY = $this->suspended ? 0.0 : 1 / 16;
		$maxY = $this->suspended ? 1 / 2 : 5 / 32;
		return new AxisAlignedBB(
			$this->position->x, $this->position->y + $minY, $this->position->z,
			$this->position->x + 1, $this->position->y + $maxY, $this->position->z + 1
		);
	}

	public function onEntityInside(Entity $entity) : bool{
		if(!$this->disarmed && !$this->triggered && $entity->isAlive() && $entity->getBoundingBox()->intersectsWith($this->getTriggerBox())){
			$this->setTriggerState(true);
			return false;
		}
		return true;
	}

	public function onScheduledUpdate() : void{
		if(!$this->triggered){
			return;
		}

		$world = $this->position->getWorld();
		if(!$this->disarmed){
			foreach($world->getNearbyEntities($this->getTriggerBox()) as $entity){
				if($entity->isAlive()){
					$world->scheduleDelayedBlockUpdate($this->position, 10);
					return;
				}
			}
		}
		$this->setTriggerState(false);
	}

	private function setTriggerState(bool $triggered) : void{
		$wire = (clone $this)->setTriggered($triggered);
		$this->position->getWorld()->setBlock($this->position, $wire);
		$wire->onNearbyBlockChange();
	}

	/** @internal */
	public function updateConnection(bool $connected = false) : void{
		// A crossing stays attached while either of its two lines remains complete.
		if(!$connected){
			$connected = !$this->disarmed && $this->hasCompleteLine();
		}
		if($this->connected !== $connected){
			$this->position->getWorld()->setBlock($this->position, (clone $this)->setConnected($connected));
		}
	}

	private function hasCompleteLine() : bool{
		foreach([Facing::NORTH, Facing::WEST] as $face){
			$wires = [];
			if(self::scanLine($this, $face, $wires) !== null &&
				self::scanLine($this, Facing::opposite($face), $wires) !== null &&
				count($wires) + 2 <= TripwireHook::MAX_LINE_LENGTH
			){
				return true;
			}
		}
		return false;
	}

	/**
	 * @internal
	 * @param list<Tripwire> $wires
	 */
	public static function scanLine(Block $start, int $face, array &$wires) : ?TripwireHook{
		$pos = $start->getPosition();
		$world = $pos->getWorld();
		for($distance = 1; $distance <= TripwireHook::MAX_LINE_LENGTH; ++$distance){
			$next = $pos->getSide($face, $distance);
			if(!$world->isInLoadedTerrain($next)){
				break;
			}
			$block = $world->getBlock($next);
			if($block instanceof Tripwire && !$block->isDisarmed()){
				$wires[] = $block;
			}else{
				return $block instanceof TripwireHook && $block->getFacing() === Facing::opposite($face) ? $block : null;
			}
		}
		return null;
	}
}
