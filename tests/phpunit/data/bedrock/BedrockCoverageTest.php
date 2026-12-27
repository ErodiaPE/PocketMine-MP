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

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\item\BlockItemIdMap;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\inventory\json\CreativeGroupData;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function json_decode;
use function sort;
use const JSON_THROW_ON_ERROR;
use const SORT_STRING;

final class BedrockCoverageTest extends TestCase{
	public function testPublicRegistriesAreOrderedByFactoryName() : void{
		foreach([VanillaBlocks::getAll(), VanillaItems::getAll()] as $registry){
			$names = array_keys($registry);
			$sorted = $names;
			sort($sorted, SORT_STRING);
			self::assertSame($sorted, $names);
		}
	}

	public function testEveryCanonicalStateCanBeReadAndWrittenToThePalette() : void{
		$reader = GlobalBlockStateHandlers::getDeserializer();
		$writer = GlobalBlockStateHandlers::getSerializer();
		$palette = TypeConverter::getInstance()->getBlockTranslator()->getBlockStateDictionary();
		foreach(BlockStateDictionary::loadPaletteFromString(Filesystem::fileGetContents(BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT)) as $state){
			$id = $reader->deserialize($state);
			$result = $writer->serialize($id);
			self::assertNotNull($palette->lookupStateIdFromData($result), $state->getName());
			self::assertSame($id, $reader->deserialize($result), $state->getName());
		}
	}

	public function testCreativeItemsAndIconsSurviveNetworkRoundTrip() : void{
		$converter = TypeConverter::getInstance();
		$parser = StringToItemParser::getInstance();
		foreach(["construction", "nature", "equipment", "items"] as $category){
			$groups = CraftingManagerFromDataHelper::loadJsonArrayOfObjectsFile(Path::join(BedrockDataFiles::CREATIVE, $category . ".json"), CreativeGroupData::class);
			foreach($groups as $group){
				$entries = $group->items;
				if($group->group_icon !== null){
					$entries[] = $group->group_icon;
				}
				foreach($entries as $entry){
					self::assertNotNull($parser->parse($entry->name), $entry->name);
					$item = CraftingManagerFromDataHelper::deserializeItemStack($entry);
					self::assertNotNull($item, $entry->name);
					self::assertNotNull($converter->getItemTranslator()->toNetworkIdQuiet($item), $entry->name);
					$actual = $converter->netItemStackToCore($converter->coreItemStackToNet($item));
					self::assertTrue($item->equalsExact($actual), "$entry->name changed from $item to $actual");
				}
			}
		}
	}

	public function testRequiredItemsAndLegacyVariants() : void{
		$converter = TypeConverter::getInstance();
		$parser = StringToItemParser::getInstance();
		$reader = GlobalItemDataHandlers::getDeserializer();
		$upgrader = GlobalItemDataHandlers::getUpgrader();
		$mapping = json_decode(Filesystem::fileGetContents(BedrockDataFiles::R16_TO_CURRENT_ITEM_MAP_JSON), true, flags: JSON_THROW_ON_ERROR);
		self::assertIsArray($mapping);
		self::assertIsArray($mapping["complex"]);
		foreach($converter->getItemTypeDictionary()->getEntries() as $entry){
			$name = $entry->getStringId();
			if($name === "minecraft:air" || BlockItemIdMap::getInstance()->lookupBlockId($name) !== null){
				continue;
			}
			if($reader->getDeserializerForId($name) !== null){
				$item = $reader->deserializeType(new SavedItemData($name));
				self::assertSame($item->getTypeId(), $parser->parse($name)?->getTypeId(), $name);
				self::assertTrue($item->equalsExact($converter->netItemStackToCore($converter->coreItemStackToNet($item))), $name);
			}else{
				$variants = $mapping["complex"][$name] ?? null;
				self::assertIsArray($variants, $name);
				self::assertNotEmpty($variants, $name);
				foreach(array_keys($variants) as $meta){
					self::assertIsInt($meta);
					$item = $reader->deserializeStack($upgrader->upgradeItemTypeDataString($name, $meta, 1, null));
					self::assertFalse($item->isNull(), "$name:$meta");
					self::assertTrue($item->equalsExact($converter->netItemStackToCore($converter->coreItemStackToNet($item))), "$name:$meta");
				}
			}
		}
	}

	public function testUpgradedBlockItemsWithoutAnExplicitState() : void{
		foreach(["stone_block_slab" => "smooth_stone_slab", "skull" => "skeleton_skull", "light_block" => "light_block_0"] as $old => $new){
			$data = GlobalItemDataHandlers::getUpgrader()->upgradeItemTypeDataString("minecraft:$old", 0, 1, null);
			self::assertSame("minecraft:$new", $data->getTypeData()->getBlock()?->getName());
			self::assertFalse(GlobalItemDataHandlers::getDeserializer()->deserializeStack($data)->isNull());
		}
	}

	public function testAllRegisteredAliasesCanBeParsed() : void{
		$parser = StringToItemParser::getInstance();
		foreach($parser->getKnownAliases() as $alias){
			self::assertNotNull($parser->parse((string) $alias), (string) $alias);
		}
	}
}
