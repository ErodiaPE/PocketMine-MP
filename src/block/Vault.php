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
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;

/** Holds the terrain state of a vault. No key or reward logic. */
final class Vault extends Opaque implements HorizontalFacing{
	use HorizontalFacingTrait;

	public const INACTIVE = 0;
	public const ACTIVE = 1;
	public const UNLOCKING = 2;
	public const EJECTING = 3;

	private int $state = self::INACTIVE;
	private bool $ominous = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->boundedIntAuto(self::INACTIVE, self::EJECTING, $this->state);
		$w->bool($this->ominous);
	}

	public function getState() : int{ return $this->state; }

	/** @return $this */
	public function setState(int $state) : self{
		if($state < self::INACTIVE || $state > self::EJECTING){
			throw new \InvalidArgumentException("Invalid vault state $state");
		}
		$this->state = $state;
		return $this;
	}

	public function isOminous() : bool{ return $this->ominous; }

	/** @return $this */
	public function setOminous(bool $ominous) : self{
		$this->ominous = $ominous;
		return $this;
	}

	public function getLightLevel() : int{
		return 6;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}
}
