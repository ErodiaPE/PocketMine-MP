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

final class Seagrass extends Flowable{
	public const SINGLE = 0;
	public const DOUBLE_BOTTOM = 1;
	public const DOUBLE_TOP = 2;

	private int $part = self::SINGLE;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(self::SINGLE, self::DOUBLE_TOP, $this->part);
	}

	public function getPart() : int{ return $this->part; }

	/** @return $this */
	public function setPart(int $part) : self{
		if($part < self::SINGLE || $part > self::DOUBLE_TOP){
			throw new \InvalidArgumentException("Invalid seagrass part $part");
		}
		$this->part = $part;
		return $this;
	}

	public function canBeFlowedInto() : bool{
		return false;
	}
}
