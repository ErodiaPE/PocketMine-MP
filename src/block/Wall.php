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
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;

/**
 * @phpstan-type WallConnectionSet array<Facing::NORTH|Facing::EAST|Facing::SOUTH|Facing::WEST, WallConnectionType>
 */
class Wall extends Transparent implements Waterloggable{

	/**
	 * @var WallConnectionType[]
	 * @phpstan-var WallConnectionSet
	 */
	protected array $connections = [];
	protected bool $post = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->wallConnections($this->connections);
		$w->bool($this->post);
	}

	/**
	 * @return WallConnectionType[]
	 * @phpstan-return WallConnectionSet
	 */
	public function getConnections() : array{ return $this->connections; }

	public function getConnection(int $face) : ?WallConnectionType{
		return $this->connections[$face] ?? null;
	}

	/**
	 * @param WallConnectionType[] $connections
	 * @phpstan-param WallConnectionSet $connections
	 * @return $this
	 */
	public function setConnections(array $connections) : self{
		$this->connections = $connections;
		return $this;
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

	public function isPost() : bool{ return $this->post; }

	/** @return $this */
	public function setPost(bool $post) : self{
		$this->post = $post;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->recalculateConnections();
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onNearbyBlockChange() : void{
		if($this->recalculateConnections()){
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}

	protected function recalculateConnections() : bool{
		$above = $this->getSide(Facing::UP);
		$aboveBoxes = $above->getCollisionBoxes();
		$connections = [];
		foreach(Facing::HORIZONTAL as $facing){
			$block = $this->getSide($facing);
			if($block instanceof Air && isset($this->connections[$facing]) && !$this->position->getWorld()->isInLoadedTerrain($block->getPosition())){
				$connections[$facing] = $this->connections[$facing];
				continue;
			}
			if($block instanceof self || $block instanceof Thin ||
				($block instanceof FenceGate && Facing::axis($block->getFacing()) !== Facing::axis($facing)) ||
				$block instanceof Trapdoor ||
				$block->getSupportType(Facing::opposite($facing)) === SupportType::FULL){
				$connections[$facing] = $this->isTopCovered($aboveBoxes, $facing) ? WallConnectionType::TALL : WallConnectionType::SHORT;
			}
		}

		$north = $connections[Facing::NORTH] ?? null;
		$south = $connections[Facing::SOUTH] ?? null;
		$west = $connections[Facing::WEST] ?? null;
		$east = $connections[Facing::EAST] ?? null;
		$oppositeTall = ($north === WallConnectionType::TALL && $south === WallConnectionType::TALL) ||
			($west === WallConnectionType::TALL && $east === WallConnectionType::TALL);
		$post = $connections === [] || ($north === null) !== ($south === null) || ($west === null) !== ($east === null) ||
			($above instanceof self && $above->post) ||
			($above instanceof Torch && $above->getFacing() === Facing::UP) ||
			$above instanceof PressurePlate || $above instanceof FloorSign || $above instanceof FloorBanner ||
			$above instanceof OminousFloorBanner || $above instanceof Tripwire ||
			(!$oppositeTall && $this->isTopCovered($aboveBoxes));

		if($connections === $this->connections && $post === $this->post){
			return false;
		}
		$this->connections = $connections;
		$this->post = $post;
		return true;
	}

	/** @param list<AxisAlignedBB> $aboveBoxes */
	private function isTopCovered(array $aboveBoxes, ?int $facing = null) : bool{
		if($aboveBoxes === []){
			return false;
		}
		// A connection rises when the footprint above it reaches from the centre to that edge.
		$area = AxisAlignedBB::one()->contract(7 / 16, 0, 7 / 16);
		if($facing !== null){
			$area->extend($facing, 7 / 16);
		}
		$area->offset($this->position->x, $this->position->y + 1, $this->position->z);
		foreach($aboveBoxes as $box){
			if($box->minY <= $area->minY && $box->maxY > $area->minY &&
				$box->minX <= $area->minX && $box->maxX >= $area->maxX &&
				$box->minZ <= $area->minZ && $box->maxZ >= $area->maxZ){
				return true;
			}
		}
		return false;
	}

	protected function recalculateCollisionBoxes() : array{
		$boxes = [];
		$armInset = 5 / 16;
		if($this->post || $this->connections === []){
			$boxes[] = AxisAlignedBB::one()->extend(Facing::UP, 0.5)->contract(0.25, 0, 0.25);
		}
		foreach([[Facing::NORTH, Facing::SOUTH, Axis::X], [Facing::WEST, Facing::EAST, Axis::Z]] as [$negative, $positive, $axis]){
			if(isset($this->connections[$negative]) || isset($this->connections[$positive])){
				$boxes[] = AxisAlignedBB::one()->extend(Facing::UP, 0.5)->squash($axis, $armInset)
					->trim($negative, isset($this->connections[$negative]) ? 0 : $armInset)
					->trim($positive, isset($this->connections[$positive]) ? 0 : $armInset);
			}
		}
		return $boxes;
	}

	public function getSupportType(int $facing) : SupportType{
		return Facing::axis($facing) === Axis::Y ? SupportType::CENTER : SupportType::NONE;
	}
}
