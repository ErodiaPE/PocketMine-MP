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

use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\HorizontalFacingTrait;
use pocketmine\block\utils\RedstoneSignalEmitter;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;

class TripwireHook extends Flowable implements HorizontalFacing, RedstoneSignalEmitter, FlowingWaterloggable{
	use HorizontalFacingTrait;

	public const MAX_LINE_LENGTH = 41;

	protected bool $connected = false;
	protected bool $powered = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->bool($this->connected);
		$w->bool($this->powered);
	}

	public function isConnected() : bool{ return $this->connected; }

	/** @return $this */
	public function setConnected(bool $connected) : self{
		$this->connected = $connected;
		return $this;
	}

	public function isPowered() : bool{ return $this->powered; }

	/** @return $this */
	public function setPowered(bool $powered) : self{
		$this->powered = $powered;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if(Facing::axis($face) !== Axis::Y && $blockReplace->getAdjacentSupportType(Facing::opposite($face))->hasCenterSupport()){
			$this->facing = $face;
			return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
		}
		return false;
	}

	public function onPostPlace() : void{
		$this->updateLine();
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		$support = $this->position->getSide(Facing::opposite($this->facing));
		if(!$world->isInLoadedTerrain($support)){
			return;
		}
		if(!$this->getAdjacentSupportType(Facing::opposite($this->facing))->hasCenterSupport()){
			$world->useBreakOn($this->position);
			return;
		}
		$this->updateLine();
	}

	/** @internal */
	public function updateLine() : void{
		$wires = [];
		$other = Tripwire::scanLine($this, $this->facing, $wires);
		$connected = $other !== null && $wires !== [];
		$powered = false;
		if($connected){
			foreach($wires as $wire){
				if($wire->isTriggered()){
					$powered = true;
					break;
				}
			}
		}
		$this->applyLineState($connected, $powered);
		if($connected){
			$other->applyLineState(true, $powered);
		}
		foreach($wires as $wire){
			$wire->updateConnection($connected);
		}
	}

	private function applyLineState(bool $connected, bool $powered) : void{
		if($this->connected !== $connected || $this->powered !== $powered){
			$this->position->getWorld()->setBlock($this->position, (clone $this)->setConnected($connected)->setPowered($powered));
		}
	}
}
