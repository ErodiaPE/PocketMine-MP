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

/**
 * Reports which canonical Bedrock block states and items PocketMine-MP does not support, as JSON on stdout.
 */

namespace pocketmine\tools\audit_bedrock_coverage;

use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\block\BlockStateSerializeException;
use pocketmine\data\bedrock\item\BlockItemIdMap;
use pocketmine\data\bedrock\item\ItemTypeDeserializeException;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\inventory\json\CreativeGroupData;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\convert\ItemTypeDictionaryFromDataHelper;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function is_array;
use function is_int;
use function json_decode;
use function json_encode;
use function ksort;
use function sort;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const SORT_STRING;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @return mixed[]
 */
function auditBlocks() : array{
	$deserializer = GlobalBlockStateHandlers::getDeserializer();
	$serializer = GlobalBlockStateHandlers::getSerializer();

	$blocks = [];
	foreach(BlockStateDictionary::loadPaletteFromString(Filesystem::fileGetContents(BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT)) as $state){
		$name = $state->getName();
		$blocks[$name] ??= ["states" => 0, "failed" => 0, "normalised" => 0, "errors" => [], "normalisedTo" => [], "changedProperties" => []];
		$blocks[$name]["states"]++;
		try{
			$result = $serializer->serialize($deserializer->deserialize($state));
		}catch(BlockStateDeserializeException | BlockStateSerializeException $e){
			$blocks[$name]["failed"]++;
			$blocks[$name]["errors"][] = $e->getMessage();
			continue;
		}

		//BlockStateData::equals() ignores version and property order, but checks NBT types.
		$before = $state->getStates();
		$after = $result->getStates();
		if($state->equals($result)){
			continue;
		}
		$blocks[$name]["normalised"]++;
		$blocks[$name]["normalisedTo"][] = $result->getName();
		foreach(Utils::stringifyKeys($before + $after) as $property => $_){
			if(!isset($before[$property], $after[$property]) || !$before[$property]->equals($after[$property])){
				$blocks[$name]["changedProperties"][] = $property;
			}
		}
	}
	ksort($blocks, SORT_STRING);

	$report = ["absent" => [], "partial" => [], "normalised" => []];
	$totals = ["names" => count($blocks), "states" => 0, "failedStates" => 0, "absentStates" => 0, "partialFailedStates" => 0, "normalisedStates" => 0];
	foreach(Utils::stringifyKeys($blocks) as $name => $block){
		$totals["states"] += $block["states"];
		$totals["failedStates"] += $block["failed"];
		$totals["normalisedStates"] += $block["normalised"];

		if($block["failed"] > 0){
			$category = $block["failed"] === $block["states"] ? "absent" : "partial";
			$totals[$category === "absent" ? "absentStates" : "partialFailedStates"] += $block["failed"];
			$report[$category][$name] = [
				"states" => $block["states"],
				"failed" => $block["failed"],
				"errors" => sortedUnique($block["errors"])
			];
		}
		if($block["normalised"] > 0){
			$report["normalised"][$name] = [
				"states" => $block["states"],
				"normalised" => $block["normalised"],
				"to" => sortedUnique($block["normalisedTo"]),
				"changedProperties" => sortedUnique($block["changedProperties"])
			];
		}
	}
	$result = [];
	foreach(["absent", "partial", "normalised"] as $category){
		$totals[$category . "Names"] = count($report[$category]);
		$result[$category] = (object) $report[$category];
	}

	return ["totals" => $totals] + $result;
}

/**
 * Non-block items from required_item_list which can't be loaded by their ID. Many of these are legacy aliases which
 * the client still declares, so this is not a list of missing features by itself.
 *
 * @return mixed[]
 */
function auditRequiredItems() : array{
	$dictionary = ItemTypeDictionaryFromDataHelper::loadFromString(Filesystem::fileGetContents(BedrockDataFiles::REQUIRED_ITEM_LIST_JSON));

	$total = 0;
	$missing = [];
	foreach($dictionary->getEntries() as $entry){
		$name = $entry->getStringId();
		if(BlockItemIdMap::getInstance()->lookupBlockId($name) !== null){
			continue;
		}
		$total++;
		if(GlobalItemDataHandlers::getDeserializer()->getDeserializerForId($name) === null){
			$missing[] = $name;
		}
	}
	sort($missing, SORT_STRING);

	$mapping = json_decode(Filesystem::fileGetContents(BedrockDataFiles::R16_TO_CURRENT_ITEM_MAP_JSON), true, flags: JSON_THROW_ON_ERROR);
	if(!is_array($mapping) || !is_array($mapping["complex"] ?? null)){
		throw new \UnexpectedValueException("Expected a mapping of legacy IDs to metadata variants");
	}
	$legacy = [];
	$unresolved = [];
	$failures = [];
	$variants = 0;
	foreach($missing as $name){
		if($name === "minecraft:air"){
			continue; //Empty stacks aren't items.
		}
		$metas = $mapping["complex"][$name] ?? null;
		if(!is_array($metas)){
			$unresolved[] = $name;
			continue;
		}
		$legacy[] = $name;
		foreach(array_keys($metas) as $meta){
			if(!is_int($meta)){
				throw new \UnexpectedValueException("Expected numeric metadata for $name");
			}
			++$variants;
			try{
				$data = GlobalItemDataHandlers::getUpgrader()->upgradeItemTypeDataString($name, $meta, 1, null);
				GlobalItemDataHandlers::getDeserializer()->deserializeStack($data);
			}catch(SavedDataLoadingException | ItemTypeDeserializeException $e){
				$failures["$name:$meta"] = $e->getMessage();
			}
		}
	}

	return [
		"totals" => [
			"nonBlockItems" => $total,
			"withoutDeserializer" => count($missing),
			"legacyNames" => count($legacy),
			"legacyVariants" => $variants,
			"failedLegacyVariants" => count($failures),
			"unresolvedNames" => count($unresolved)
		],
		"withoutDeserializer" => $missing,
		"legacy" => $legacy,
		"failedLegacyVariants" => (object) $failures,
		"unresolved" => $unresolved
	];
}

/**
 * Creative inventory entries (including group icons) which can't be deserialized, i.e. things players can't obtain.
 *
 * @return mixed[]
 */
function auditCreative() : array{
	$entries = [];
	foreach(["construction", "nature", "equipment", "items"] as $category){
		foreach(CraftingManagerFromDataHelper::loadJsonArrayOfObjectsFile(Path::join(BedrockDataFiles::CREATIVE, $category . ".json"), CreativeGroupData::class) as $group){
			foreach($group->items as $item){
				$entries[] = ["items", $item];
			}
			if($group->group_icon !== null){
				$entries[] = ["icons", $group->group_icon];
			}
		}
	}

	$totals = ["items" => 0, "missingItems" => 0, "icons" => 0, "missingIcons" => 0];
	$names = [];
	foreach($entries as [$kind, $item]){
		$totals[$kind]++;
		$names[$item->name] ??= ["entries" => 0, "missing" => 0];
		$names[$item->name]["entries"]++;
		if(CraftingManagerFromDataHelper::deserializeItemStack($item) === null){
			$totals[$kind === "items" ? "missingItems" : "missingIcons"]++;
			$names[$item->name]["missing"]++;
		}
	}
	ksort($names, SORT_STRING);

	$report = ["absent" => [], "partial" => []];
	foreach(Utils::stringifyKeys($names) as $name => $counts){
		if($counts["missing"] > 0){
			$report[$counts["missing"] === $counts["entries"] ? "absent" : "partial"][$name] = $counts + [
				"block" => BlockItemIdMap::getInstance()->lookupBlockId($name) !== null
			];
		}
	}
	$result = [];
	foreach(["absent", "partial"] as $category){
		$totals[$category . "Names"] = count($report[$category]);
		$result[$category] = (object) $report[$category];
	}

	return ["totals" => $totals] + $result;
}

/**
 * @param string[] $values
 *
 * @return string[]
 */
function sortedUnique(array $values) : array{
	$result = array_values(array_unique($values));
	sort($result, SORT_STRING);
	return $result;
}

echo json_encode([
	"blocks" => auditBlocks(),
	"requiredItems" => auditRequiredItems(),
	"creative" => auditCreative()
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
