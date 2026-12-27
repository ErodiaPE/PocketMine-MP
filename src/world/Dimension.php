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

namespace pocketmine\world;

use function is_string;
use function strtolower;
use function trim;

/**
 * The Bedrock dimension of a world, independent of its folder name and terrain generator.
 * The backing values are the IDs used by the client and in level.dat.
 */
enum Dimension : int{
	case OVERWORLD = 0;
	case NETHER = 1;
	case THE_END = 2;

	public static function fromConfig(mixed $value) : ?self{
		return match(is_string($value) ? strtolower(trim($value)) : $value){
			0, "0", "overworld" => self::OVERWORLD,
			1, "1", "nether" => self::NETHER,
			2, "2", "end", "the_end" => self::THE_END,
			default => null
		};
	}

	public function getMinY() : int{
		return $this === self::OVERWORLD ? World::Y_MIN : 0;
	}

	/** Exclusive upper build limit. */
	public function getMaxY() : int{
		return match($this){
			self::OVERWORLD => World::Y_MAX,
			self::NETHER => 128,
			self::THE_END => 256
		};
	}
}
