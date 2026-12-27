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

namespace pocketmine\block\tile;

use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\ShortTag;

final class SculkCatalyst extends PreservedDataTile{
	private const TAG_CURSORS = "cursors";

	/** Returns the charge of the imported cursors at this block position. */
	public function getChargeAt(Vector3 $position) : int{
		$cursors = $this->getStoredTag(self::TAG_CURSORS);
		if(!$cursors instanceof ListTag || ($cursors = $cursors->cast(CompoundTag::class)) === null){
			return 0;
		}

		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$charge = 0;
		foreach($cursors as $cursor){
			$amount = $cursor->getTag("charge");
			if($amount instanceof ShortTag && $amount->getValue() > 0
				&& self::readIntegerTag($cursor->getTag("x")) === $x
				&& self::readIntegerTag($cursor->getTag("y")) === $y
				&& self::readIntegerTag($cursor->getTag("z")) === $z
			){
				$charge += $amount->getValue();
			}
		}
		return $charge;
	}
}
