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

namespace pocketmine\item;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\LongTag;

final class FilledMap extends Item{

	private const TAG_MAP_ID = "map_uuid";
	private const TAG_DISPLAY_PLAYERS = "map_display_players";
	private const TAG_NAME_INDEX = "map_name_index";

	public function getMapId() : ?int{
		$id = $this->getNamedTag()->getTag(self::TAG_MAP_ID);
		return $id instanceof LongTag && $id->getValue() > 0 ? $id->getValue() : null;
	}

	public function isLocator() : bool{
		$locator = $this->getNamedTag()->getTag(self::TAG_DISPLAY_PLAYERS);
		return $locator instanceof ByteTag && $locator->getValue() !== 0;
	}

	public function setMap(int $id, bool $locator) : void{
		if($id <= 0){
			throw new \InvalidArgumentException("Invalid map ID");
		}
		$this->getNamedTag()
			->setLong(self::TAG_MAP_ID, $id)
			->setByte(self::TAG_DISPLAY_PLAYERS, $locator ? 1 : 0)
			->setInt(self::TAG_NAME_INDEX, 0);
	}
}
