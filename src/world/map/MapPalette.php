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

namespace pocketmine\world\map;

use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeTags;
use pocketmine\block\Flowable;
use pocketmine\block\Leaves;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\SnowLayer;
use pocketmine\block\utils\Colored;
use pocketmine\block\utils\WoodMaterial;
use pocketmine\world\format\Chunk;
use function max;
use function pack;

final class MapPalette{

	/** @var array<int, string> */
	private static array $pixels = [];

	public static function sample(Chunk $chunk, int $x, int $y, int $z, int $minY) : string{
		// Skip surface plants and glass without scanning an unbounded column.
		$limit = max($minY, $y - 7);
		for(; $y >= $limit; --$y){
			$state = $chunk->getBlockStateId($x, $y, $z);
			$pixel = self::$pixels[$state] ??= self::resolve($state);
			if($pixel !== ""){
				return $pixel;
			}
		}

		return "\x00\x00\x00\x00";
	}

	private static function resolve(int $state) : string{
		$block = RuntimeBlockStateRegistry::getInstance()->fromStateId($state);
		$id = $block->getTypeId();
		if(
			($block instanceof Flowable && !$block instanceof SnowLayer) ||
			$id === BlockTypeIds::AIR || $id === BlockTypeIds::GLASS ||
			$id === BlockTypeIds::GLASS_PANE || $id === BlockTypeIds::TINTED_GLASS
		){
			return "";
		}

		$rgb = match(true){
			$id === BlockTypeIds::WATER => 0x4040ff,
			$id === BlockTypeIds::LAVA => 0xff0000,
			$id === BlockTypeIds::GRASS => 0x7fb238,
			$block instanceof Leaves, $id === BlockTypeIds::MOSS_BLOCK, $id === BlockTypeIds::MOSS_CARPET => 0x007c00,
			$id === BlockTypeIds::SNOW, $block instanceof SnowLayer, $id === BlockTypeIds::POWDER_SNOW => 0xffffff,
			$id === BlockTypeIds::ICE, $id === BlockTypeIds::PACKED_ICE, $id === BlockTypeIds::BLUE_ICE => 0xa0a0ff,
			$id === BlockTypeIds::SANDSTONE, $id === BlockTypeIds::END_STONE => 0xf7e9a3,
			$id === BlockTypeIds::RED_SAND, $id === BlockTypeIds::RED_SANDSTONE => 0xd87f33,
			$block->hasTypeTag(BlockTypeTags::SAND) => 0xf7e9a3,
			$id === BlockTypeIds::PODZOL => 0x815631,
			$id === BlockTypeIds::MYCELIUM => 0x7f3fb2,
			$block->hasTypeTag(BlockTypeTags::DIRT), $id === BlockTypeIds::GRASS_PATH => 0x976d4d,
			$block->hasTypeTag(BlockTypeTags::MUD) => 0x57534d,
			$id === BlockTypeIds::CLAY => 0xa4a8b8,
			$id === BlockTypeIds::NETHERRACK, $id === BlockTypeIds::MAGMA, $id === BlockTypeIds::CRIMSON_NYLIUM => 0x700200,
			$id === BlockTypeIds::WARPED_NYLIUM => 0x167e86,
			$id === BlockTypeIds::OBSIDIAN, $id === BlockTypeIds::BEDROCK, $id === BlockTypeIds::COBBLED_DEEPSLATE => 0x454047,
			$block instanceof Colored => $block->getColor()->getRgbValue()->toARGB() & 0x00ffffff,
			$block instanceof WoodMaterial => 0x8f7748,
			default => 0x707070,
		};
		return pack("N", ($rgb << 8) | 0xff);
	}
}
