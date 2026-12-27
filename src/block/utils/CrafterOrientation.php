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

namespace pocketmine\block\utils;

use pocketmine\math\Facing;

/** Front face followed by top face. The lowercase case name is the Bedrock state value. */
enum CrafterOrientation{
	case DOWN_EAST;
	case DOWN_NORTH;
	case DOWN_SOUTH;
	case DOWN_WEST;
	case UP_EAST;
	case UP_NORTH;
	case UP_SOUTH;
	case UP_WEST;
	case WEST_UP;
	case EAST_UP;
	case NORTH_UP;
	case SOUTH_UP;

	public static function fromFacings(int $front, int $horizontalTop) : self{
		return match($front){
			Facing::DOWN => match($horizontalTop){
				Facing::EAST => self::DOWN_EAST,
				Facing::NORTH => self::DOWN_NORTH,
				Facing::SOUTH => self::DOWN_SOUTH,
				default => self::DOWN_WEST
			},
			Facing::UP => match($horizontalTop){
				Facing::EAST => self::UP_EAST,
				Facing::NORTH => self::UP_NORTH,
				Facing::SOUTH => self::UP_SOUTH,
				default => self::UP_WEST
			},
			Facing::WEST => self::WEST_UP,
			Facing::EAST => self::EAST_UP,
			Facing::NORTH => self::NORTH_UP,
			default => self::SOUTH_UP
		};
	}
}
