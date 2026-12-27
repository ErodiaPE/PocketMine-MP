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

namespace pocketmine\data\bedrock;

use pocketmine\item\BoatType;
use pocketmine\utils\SingletonTrait;

final class BoatTypeIdMap{
	use SingletonTrait;
	/** @phpstan-use IntSaveIdMapTrait<BoatType> */
	use IntSaveIdMapTrait;

	private function __construct(){
		foreach(BoatType::cases() as $case){
			$this->register(match($case){
				BoatType::OAK => 0,
				BoatType::SPRUCE => 1,
				BoatType::BIRCH => 2,
				BoatType::JUNGLE => 3,
				BoatType::ACACIA => 4,
				BoatType::DARK_OAK => 5,
				BoatType::MANGROVE => 6,
				BoatType::BAMBOO => 7,
				BoatType::CHERRY => 8,
				BoatType::PALE_OAK => 9,
				BoatType::POPLAR => 10,
			}, $case);
		}
	}
}
