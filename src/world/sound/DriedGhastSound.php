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

namespace pocketmine\world\sound;

use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;

enum DriedGhastSound : string implements Sound{
	case AMBIENT = "block.dried_ghast.ambient";
	case AMBIENT_WATER = "block.dried_ghast.ambient_water";
	case SOAK = "block.dried_ghast.place_in_water";
	case STATE_CHANGE = "block.dried_ghast.state_change";

	public function encode(Vector3 $pos) : array{
		return [PlaySoundPacket::create($this->value, $pos->x, $pos->y, $pos->z, 1, 1, 0, false, null, null, null, null)];
	}
}
