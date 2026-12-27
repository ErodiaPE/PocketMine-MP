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

use pocketmine\block\utils\AnyFacing;
use pocketmine\block\utils\AnyFacingTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\item\Item;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;

/** Head of an extended piston. The base is the block behind it. */
class PistonArmCollision extends Transparent implements AnyFacing, Waterloggable{
	use AnyFacingTrait;

	public function isSticky() : bool{
		return false;
	}

	private function getBase() : ?Piston{
		$base = $this->getSide(Facing::opposite($this->facing));
		return $base instanceof Piston && $base->isSticky() === $this->isSticky() && $base->getFacing() === $this->facing ? $base : null;
	}

	public function getAffectedBlocks() : array{
		$base = $this->getBase();
		return $base !== null ? [$this, $base] : parent::getAffectedBlocks();
	}

	public function onNearbyBlockChange() : void{
		if($this->getBase() === null){
			$this->position->getWorld()->setBlock($this->position, VanillaBlocks::AIR());
		}
	}

	public function getDrops(Item $item) : array{
		return [];
	}

	public function asItem() : Item{
		return VanillaBlocks::PISTON()->asItem();
	}

	protected function recalculateCollisionBoxes() : array{
		$rod = AxisAlignedBB::one()->trim($this->facing, 4 / 16);
		foreach([Axis::X, Axis::Y, Axis::Z] as $axis){
			if($axis !== Facing::axis($this->facing)){
				$rod->squash($axis, 6 / 16);
			}
		}
		return [AxisAlignedBB::one()->trim(Facing::opposite($this->facing), 12 / 16), $rod];
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === $this->facing ? SupportType::FULL : SupportType::NONE;
	}
}
