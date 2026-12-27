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

use pocketmine\block\utils\SupportType;
use pocketmine\block\utils\WallConnectionType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function count;
use function mt_rand;

/**
 * A moss carpet which can climb the sides of adjacent blocks. The lower part lies on the floor, the optional upper part
 * only consists of sides.
 */
class PaleMossCarpet extends Flowable implements Waterloggable{

	/**
	 * @var WallConnectionType[]
	 * @phpstan-var array<Facing::NORTH|Facing::EAST|Facing::SOUTH|Facing::WEST, WallConnectionType>
	 */
	protected array $connections = [];
	protected bool $top = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->wallConnections($this->connections);
		$w->bool($this->top);
	}

	public function getConnection(int $face) : ?WallConnectionType{
		return $this->connections[$face] ?? null;
	}

	/** @return $this */
	public function setConnection(int $face, ?WallConnectionType $type) : self{
		if($face !== Facing::NORTH && $face !== Facing::SOUTH && $face !== Facing::WEST && $face !== Facing::EAST){
			throw new \InvalidArgumentException("Facing can only be north, east, south or west");
		}
		if($type !== null){
			$this->connections[$face] = $type;
		}else{
			unset($this->connections[$face]);
		}
		return $this;
	}

	public function isTop() : bool{ return $this->top; }

	/** @return $this */
	public function setTop(bool $top) : self{
		$this->top = $top;
		return $this;
	}

	public function isSolid() : bool{ return !$this->top; }

	protected function recalculateCollisionBoxes() : array{
		return $this->top ? [] : [AxisAlignedBB::one()->trim(Facing::UP, 15 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$below = $block->getSide(Facing::DOWN);
		return $this->top ?
			$below instanceof PaleMossCarpet && !$below->top :
			$below->getTypeId() !== BlockTypeIds::AIR;
	}

	private function canCling(Block $at, int $face) : bool{
		return $at->getSide($face)->getSupportType(Facing::opposite($face)) === SupportType::FULL;
	}

	/**
	 * Returns the lower part and the optional (randomly generated) upper part to be placed at the given position.
	 *
	 * @return PaleMossCarpet[]|null[]
	 * @phpstan-return array{PaleMossCarpet, PaleMossCarpet|null}
	 */
	public function createParts(Block $at) : array{
		$base = (clone $this)->setTop(false);
		$upper = (clone $this)->setTop(true);
		$base->connections = [];
		$upper->connections = [];

		$above = $at->getSide(Facing::UP);
		$pos = $above->getPosition();
		$canGrowUp = $above->getTypeId() === BlockTypeIds::AIR && $pos->getWorld()->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());

		foreach(Facing::HORIZONTAL as $face){
			if(!$this->canCling($at, $face)){
				continue;
			}
			$base->connections[$face] = WallConnectionType::SHORT;
			if($canGrowUp && $this->canCling($above, $face) && mt_rand(0, 1) === 1){
				$base->connections[$face] = WallConnectionType::TALL;
				$upper->connections[$face] = WallConnectionType::SHORT;
			}
		}

		return [$base, count($upper->connections) > 0 ? $upper : null];
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		return $this->canBeSupportedAt($blockReplace) && parent::canBePlacedAt($blockReplace, $clickVector, $face, $isClickedBlock);
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		[$base, $upper] = $this->createParts($blockReplace);
		$pos = $blockReplace->getPosition();
		$tx->addBlock($pos, $base);
		if($upper !== null){
			$tx->addBlock($pos->getSide(Facing::UP), $upper);
		}
		return true;
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		if(!$this->canBeSupportedAt($this)){
			$world->useBreakOn($this->position);
			return;
		}

		$other = $this->getSide($this->top ? Facing::DOWN : Facing::UP);
		$connections = [];
		foreach($this->connections as $face => $type){
			//existing sides can disappear, but new ones never appear
			if($this->canCling($this, $face) && (!$this->top || ($other instanceof PaleMossCarpet && $other->getConnection($face) !== null))){
				$connections[$face] = !$this->top && $other instanceof PaleMossCarpet && $other->top && $other->getConnection($face) !== null ?
					WallConnectionType::TALL :
					WallConnectionType::SHORT;
			}
		}

		if($this->top && count($connections) === 0){
			$world->setBlock($this->position, VanillaBlocks::AIR());
		}elseif($connections !== $this->connections){
			$this->connections = $connections;
			$world->setBlock($this->position, $this);
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return $this->top ? [] : [$this->asItem()];
	}

	public function getFlameEncouragement() : int{
		return 15;
	}

	public function getFlammability() : int{
		return 100;
	}
}
