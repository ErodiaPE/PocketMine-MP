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

namespace pocketmine\world\generator;

use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\data\bedrock\block\BlockTypeNames;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_fill_keys;

class WorldgenBlocksTest extends TestCase{

	public function testCanonicalGenerationBlockStatesRoundTrip() : void{
		$seen = array_fill_keys([
			BlockTypeNames::CLOSED_EYEBLOSSOM,
			BlockTypeNames::FIREFLY_BUSH,
			BlockTypeNames::MANGROVE_PROPAGULE,
			BlockTypeNames::OPEN_EYEBLOSSOM,
			BlockTypeNames::PALE_HANGING_MOSS,
			BlockTypeNames::PALE_MOSS_BLOCK,
			BlockTypeNames::PALE_MOSS_CARPET,
			BlockTypeNames::SCULK_SENSOR,
			BlockTypeNames::SCULK_VEIN,
			BlockTypeNames::SHORT_DRY_GRASS,
			BlockTypeNames::TALL_DRY_GRASS
		], false);
		$dictionary = BlockStateDictionary::loadFromString(
			Filesystem::fileGetContents(BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT),
			Filesystem::fileGetContents(BedrockDataFiles::BLOCK_STATE_META_MAP_JSON),
			true
		);
		$deserializer = GlobalBlockStateHandlers::getDeserializer();
		$serializer = GlobalBlockStateHandlers::getSerializer();
		$fallbackId = $deserializer->deserialize(GlobalBlockStateHandlers::getUnknownBlockStateData());

		foreach($dictionary->getStates() as $networkId => $entry){
			$name = $entry->getStateName();
			if(!isset($seen[$name])){
				continue;
			}
			$seen[$name] = true;
			$state = $entry->generateStateData();
			$internalId = $deserializer->deserialize($state);
			self::assertNotSame($fallbackId, $internalId, "$name ($networkId) fell back to info_update");
			$serialized = $serializer->serialize($internalId);
			self::assertTrue($state->toVanillaNbt()->equals($serialized->toVanillaNbt()), "$name ($networkId) did not round-trip");
		}

		foreach($seen as $name => $found){
			self::assertTrue($found, "No canonical states for $name");
		}
	}
}
