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

use pocketmine\block\utils\StaticSupportTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;

final class PaleMossCarpet extends Transparent{
	use StaticSupportTrait;

	public const SIDE_NONE = 0;
	public const SIDE_SHORT = 1;
	public const SIDE_TALL = 2;

	private int $north = self::SIDE_NONE;
	private int $south = self::SIDE_NONE;
	private int $west = self::SIDE_NONE;
	private int $east = self::SIDE_NONE;
	private bool $upper = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(self::SIDE_NONE, self::SIDE_TALL, $this->north);
		$w->boundedIntAuto(self::SIDE_NONE, self::SIDE_TALL, $this->south);
		$w->boundedIntAuto(self::SIDE_NONE, self::SIDE_TALL, $this->west);
		$w->boundedIntAuto(self::SIDE_NONE, self::SIDE_TALL, $this->east);
		$w->bool($this->upper);
	}

	/** @param int $face one of the horizontal Facing constants */
	public function getSideHeight(int $face) : int{
		return match($face){
			Facing::NORTH => $this->north,
			Facing::SOUTH => $this->south,
			Facing::WEST => $this->west,
			Facing::EAST => $this->east,
			default => throw new \InvalidArgumentException("Facing must be horizontal")
		};
	}

	/**
	 * @param int $face one of the horizontal Facing constants
	 * @return $this
	 */
	public function setSideHeight(int $face, int $height) : self{
		if($height < self::SIDE_NONE || $height > self::SIDE_TALL){
			throw new \InvalidArgumentException("Invalid carpet side height $height");
		}
		match($face){
			Facing::NORTH => $this->north = $height,
			Facing::SOUTH => $this->south = $height,
			Facing::WEST => $this->west = $height,
			Facing::EAST => $this->east = $height,
			default => throw new \InvalidArgumentException("Facing must be horizontal")
		};
		return $this;
	}

	public function isUpper() : bool{ return $this->upper; }

	/** @return $this */
	public function setUpper(bool $upper) : self{
		$this->upper = $upper;
		return $this;
	}

	public function isSolid() : bool{
		return false;
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	protected function recalculateCollisionBoxes() : array{
		return $this->upper ? [] : [AxisAlignedBB::one()->trim(Facing::UP, 15 / 16)];
	}

	private function canBeSupportedAt(Block $block) : bool{
		$below = $block->getSide(Facing::DOWN);
		return $this->upper ? $below->hasSameTypeId($this) : $below->getTypeId() !== BlockTypeIds::AIR;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return $this->upper ? [] : parent::getDropsForCompatibleTool($item);
	}
}
