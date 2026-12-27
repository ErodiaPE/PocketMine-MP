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
use pocketmine\block\tile\Comparator;
use pocketmine\block\tile\Container;
use pocketmine\block\utils\AnalogRedstoneSignalEmitter;
use pocketmine\block\utils\AnalogRedstoneSignalEmitterTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\HorizontalFacingTrait;
use pocketmine\block\utils\PoweredByRedstone;
use pocketmine\block\utils\PoweredByRedstoneTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\StaticSupportTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function assert;
use function floor;
use function intdiv;
use function max;
use function min;

class RedstoneComparator extends Flowable implements AnalogRedstoneSignalEmitter, PoweredByRedstone, HorizontalFacing, FlowingWaterloggable{
	use HorizontalFacingTrait;
	use AnalogRedstoneSignalEmitterTrait;
	use PoweredByRedstoneTrait;
	use StaticSupportTrait;

	protected bool $isSubtractMode = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->bool($this->isSubtractMode);
		$w->bool($this->powered);
	}

	public function readStateFromWorld() : Block{
		parent::readStateFromWorld();
		$tile = $this->position->getWorld()->getTile($this->position);
		if($tile instanceof Comparator){
			$this->signalStrength = $tile->getSignalStrength();
		}

		return $this;
	}

	public function writeStateToWorld() : void{
		parent::writeStateToWorld();
		$tile = $this->position->getWorld()->getTile($this->position);
		assert($tile instanceof Comparator);
		$tile->setSignalStrength($this->signalStrength);
	}

	public function isSubtractMode() : bool{
		return $this->isSubtractMode;
	}

	/** @return $this */
	public function setSubtractMode(bool $isSubtractMode) : self{
		$this->isSubtractMode = $isSubtractMode;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim(Facing::UP, 7 / 8)];
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($player !== null){
			$this->facing = Facing::opposite($player->getHorizontalFacing());
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		$this->isSubtractMode = !$this->isSubtractMode;
		$this->position->getWorld()->setBlock($this->position, $this);
		return true;
	}

	private function canBeSupportedAt(Block $block) : bool{
		return $block->getAdjacentSupportType(Facing::DOWN) !== SupportType::NONE;
	}

	public static function getContainerSignal(Inventory $inventory) : int{
		$size = $inventory->getSize();
		if($inventory instanceof CrafterInventory){
			$occupied = 0;
			for($i = 0; $i < $size; ++$i){
				if($inventory->isSlotDisabled($i) || !$inventory->isSlotEmpty($i)){
					++$occupied;
				}
			}
			return $occupied;
		}
		$fullness = 0.0;
		foreach($inventory->getContents() as $item){
			$capacity = min($inventory->getMaxStackSize(), $item->getMaxStackSize());
			$fullness += min(1.0, $item->getCount() / max(1, $capacity));
		}
		return $fullness > 0 && $size > 0 ? 1 + (int) floor(14 * $fullness / $size) : 0;
	}

	private function readAnalogOutput(Block $block) : ?int{
		$output = match(true){
			$block instanceof Cake => 14 - 2 * $block->getBites(),
			$block instanceof Composter => $block->getFillLevel(),
			$block instanceof FillableCauldron => intdiv($block->getFillLevel() + 1, 2),
			$block instanceof Cauldron => 0,
			$block instanceof CopperBulb => $block->isLit() ? 15 : 0,
			$block instanceof ChiseledBookshelf => ($block->getLastInteractedSlot()->value ?? -1) + 1,
			$block instanceof ItemFrame => $block->getFramedItem() === null ? 0 : $block->getItemRotation() + 1,
			$block instanceof RespawnAnchor => intdiv(15 * $block->getCharges(), 4),
			$block instanceof SculkSensor => $block->getLastVibrationFrequency(),
			default => null
		};
		if($output !== null){
			return $output;
		}
		$world = $this->position->getWorld();
		if($block->getIdInfo()->getTileClass() === null || !$world->isInLoadedTerrain($block->getPosition())){
			return null;
		}
		$tile = $world->getTile($block->getPosition());
		return $tile instanceof Container ? self::getContainerSignal($tile->getInventory()) : null;
	}

	private function calculateOutput() : int{
		$back = $this->getSide($this->facing);
		$input = $this->readAnalogOutput($back) ?? RedstonePower::getInputFrom($this, $this->facing);
		if($input < 15 && RedstonePower::isConductor($back) && $back->getIdInfo()->getTileClass() === null){
			$input = $this->readAnalogOutput($back->getSide($this->facing)) ?? $input;
		}
		$side = 0;
		foreach([true, false] as $clockwise){
			$face = Facing::rotateY($this->facing, $clockwise);
			$source = $this->getSide($face);
			if($source instanceof RedstoneWire || $source instanceof Redstone || $source instanceof RedstoneRepeater || $source instanceof self){
				$side = max($side, RedstonePower::getOutput($source, Facing::opposite($face)));
			}
		}
		return $this->isSubtractMode ? max(0, $input - $side) : ($input >= $side ? $input : 0);
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		if(!$this->canBeSupportedAt($this)){
			$world->useBreakOn($this->position);
		}elseif($this->calculateOutput() !== $this->signalStrength || $this->powered !== ($this->signalStrength > 0)){
			$world->scheduleDelayedBlockUpdate($this->position, 2);
		}
	}

	public function onScheduledUpdate() : void{
		$output = $this->calculateOutput();
		if($output !== $this->signalStrength || $this->powered !== ($output > 0)){
			$this->position->getWorld()->setBlock($this->position, $this->setOutputSignalStrength($output)->setPowered($output > 0));
		}
	}
}
