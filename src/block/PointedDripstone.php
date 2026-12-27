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
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;

final class PointedDripstone extends Transparent{
	public const TIP = 0;
	public const MERGE = 1;
	public const FRUSTUM = 2;
	public const MIDDLE = 3;
	public const BASE = 4;

	private int $thickness = self::TIP;
	private bool $hanging = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(self::TIP, self::BASE, $this->thickness);
		$w->bool($this->hanging);
	}

	public function getThickness() : int{ return $this->thickness; }

	/** @return $this */
	public function setThickness(int $thickness) : self{
		if($thickness < self::TIP || $thickness > self::BASE){
			throw new \InvalidArgumentException("Invalid dripstone thickness $thickness");
		}
		$this->thickness = $thickness;
		return $this;
	}

	public function isHanging() : bool{ return $this->hanging; }

	/** @return $this */
	public function setHanging(bool $hanging) : self{
		$this->hanging = $hanging;
		return $this;
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	protected function recalculateCollisionBoxes() : array{
		$inset = match($this->thickness){
			self::BASE => 2 / 16,
			self::MIDDLE => 3 / 16,
			self::FRUSTUM => 4 / 16,
			default => 5 / 16
		};
		$box = AxisAlignedBB::one()->contract($inset, 0, $inset);
		if($this->thickness === self::TIP){
			$box->trim($this->hanging ? Facing::DOWN : Facing::UP, $this->hanging ? 5 / 16 : 1 / 16);
		}
		return [$box];
	}
}
