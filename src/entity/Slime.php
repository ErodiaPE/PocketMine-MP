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

namespace pocketmine\entity;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use function min;

class Slime extends Living{
	private const TAG_SIZE = "Size"; // TAG_Byte, zero-based

	private int $sizeIndex = 0;

	public static function getNetworkTypeId() : string{ return EntityIds::SLIME; }

	public static function createMedium(Location $location) : self{
		return new self($location, CompoundTag::create()->setByte(self::TAG_SIZE, 1));
	}

	public function getName() : string{
		return "Slime";
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{
		$dimension = 0.52 * ($this->sizeIndex + 1);
		return new EntitySizeInfo($dimension, $dimension);
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$tag = $nbt->getTag(self::TAG_SIZE);
		$size = $tag instanceof ByteTag || $tag instanceof IntTag ? $tag->getValue() : 0;
		if($size >= 0 && $size <= 3){
			$this->sizeIndex = $size;
		}
		$this->setSize($this->getInitialSizeInfo());
		$this->setMaxHealth(($this->sizeIndex + 1) ** 2);
		parent::initEntity($nbt);
		$this->setHealth(min($this->getHealth(), $this->getMaxHealth()));
	}

	public function saveNBT() : CompoundTag{
		return parent::saveNBT()->setByte(self::TAG_SIZE, $this->sizeIndex);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::VARIANT, $this->sizeIndex + 1);
	}
}
