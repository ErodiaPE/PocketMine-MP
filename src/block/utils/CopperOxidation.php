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

use pocketmine\utils\LegacyEnumShimTrait;
use pocketmine\world\Position;
use function abs;

/**
 * TODO: These tags need to be removed once we get rid of LegacyEnumShimTrait (PM6)
 *  These are retained for backwards compatibility only.
 *
 * @method static CopperOxidation EXPOSED()
 * @method static CopperOxidation NONE()
 * @method static CopperOxidation OXIDIZED()
 * @method static CopperOxidation WEATHERED()
 */
enum CopperOxidation : int{
	use LegacyEnumShimTrait;

	case NONE = 0;
	case EXPOSED = 1;
	case WEATHERED = 2;
	case OXIDIZED = 3;

	public function getPrevious() : ?self{
		return self::tryFrom($this->value - 1);
	}

	public function getNext() : ?self{
		return self::tryFrom($this->value + 1);
	}

	/** Conditional probability after the initial random tick roll. */
	public function getWeatheringChance(Position $position) : float{
		if($this === self::OXIDIZED){
			return 0.0;
		}

		$world = $position->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$total = 0;
		$older = 0;
		//Only visit neighbours within Manhattan distance 4. Waxed blocks don't participate.
		for($dx = -4; $dx <= 4; ++$dx){
			$radius = 4 - abs($dx);
			for($dz = -$radius; $dz <= $radius; ++$dz){
				$height = $radius - abs($dz);
				for($dy = -$height; $dy <= $height; ++$dy){
					if($dx === 0 && $dy === 0 && $dz === 0){
						continue;
					}
					$other = $world->getBlockAt($x + $dx, $y + $dy, $z + $dz, addToCache: false);
					if(!$other instanceof CopperMaterial || $other->isWaxed()){
						continue;
					}
					$level = $other->getOxidation()->value;
					if($level < $this->value){
						return 0.0;
					}
					if($level > $this->value){
						++$older;
					}
					++$total;
				}
			}
		}

		$ratio = ($older + 1) / ($total + 1);
		return $ratio * $ratio * ($this === self::NONE ? 0.75 : 1.0);
	}
}
