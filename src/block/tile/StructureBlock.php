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
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use function mb_check_encoding;
use function strlen;

class StructureBlock extends PreservedDataTile{
	private const TAG_NAME = "structureName";
	private const TAG_IGNORE_ENTITIES = "ignoreEntities";

	public function getStructureName() : string{
		return $this->getStoredString(self::TAG_NAME) ?? "";
	}

	public function setStructureName(string $name) : void{
		if(strlen($name) > 32767 || !mb_check_encoding($name, "UTF-8")){
			throw new \InvalidArgumentException("Structure name must be UTF-8 and at most 32767 bytes");
		}
		$this->setStoredTag(self::TAG_NAME, new StringTag($name));
	}

	public function ignoresEntities() : bool{
		return ($this->getStoredInteger(self::TAG_IGNORE_ENTITIES) ?? 0) !== 0;
	}

	public function setIgnoreEntities(bool $ignore) : void{
		$this->setStoredTag(self::TAG_IGNORE_ENTITIES, new ByteTag($ignore ? 1 : 0));
	}

	public function getSize() : Vector3{
		$size = $this->getVector("StructureSize");
		return $size->x >= 0 && $size->y >= 0 && $size->z >= 0 ? $size : Vector3::zero();
	}

	public function setSize(Vector3 $size) : void{
		if($size->x < 0 || $size->y < 0 || $size->z < 0){
			throw new \InvalidArgumentException("Structure size must be non-negative");
		}
		$this->setVector("StructureSize", $size);
	}

	public function getOffset() : Vector3{
		return $this->getVector("StructureOffset");
	}

	public function setOffset(Vector3 $offset) : void{
		$this->setVector("StructureOffset", $offset);
	}

	private function getVector(string $suffix) : Vector3{
		return new Vector3(
			$this->getStoredInteger("x" . $suffix) ?? 0,
			$this->getStoredInteger("y" . $suffix) ?? 0,
			$this->getStoredInteger("z" . $suffix) ?? 0
		);
	}

	private function setVector(string $suffix, Vector3 $vector) : void{
		$x = new IntTag($vector->getFloorX());
		$y = new IntTag($vector->getFloorY());
		$z = new IntTag($vector->getFloorZ());
		$this->setStoredTag("x" . $suffix, $x);
		$this->setStoredTag("y" . $suffix, $y);
		$this->setStoredTag("z" . $suffix, $z);
	}
}
