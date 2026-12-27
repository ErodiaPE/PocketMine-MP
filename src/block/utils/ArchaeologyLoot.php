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

use pocketmine\data\bedrock\item\ItemTypeDeserializeException;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use Random\Engine\PcgOneseq128XslRr64;
use Random\Randomizer;
use function array_sum;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/** @internal */
final class ArchaeologyLoot{
	private const PREFIX = "loot_tables/entities/";

	// Mojang Bedrock samples, behavior_pack/loot_tables/entities/*brushable_block*.json
	// https://github.com/Mojang/bedrock-samples/tree/8f675ac1018d3c170a8cc1027421275c7867ad2b/behavior_pack/loot_tables/entities
	private const WEIGHTS = [
		"cold_ocean_ruins_brushable_block" => [
			"explorer_pottery_sherd" => 1,
			"mourner_pottery_sherd" => 1,
			"plenty_pottery_sherd" => 1,
			"blade_pottery_sherd" => 1,
			"iron_axe" => 1,
			"emerald" => 2,
			"wheat" => 2,
			"wooden_hoe" => 2,
			"coal" => 2,
			"gold_nugget" => 2,
		],
		"desert_pyramid_brushable_block" => [
			"archer_pottery_sherd" => 1,
			"miner_pottery_sherd" => 1,
			"prize_pottery_sherd" => 1,
			"skull_pottery_sherd" => 1,
			"gunpowder" => 1,
			"tnt" => 1,
			"diamond" => 1,
			"emerald" => 1,
		],
		"desert_well_brushable_block" => [
			"arms_up_pottery_sherd" => 2,
			"brewer_pottery_sherd" => 2,
			"brick" => 1,
			"emerald" => 1,
			"stick" => 1,
			"suspicious_stew" => 1,
		],
		"empty_brushable_block" => [],
		"trail_ruins_brushable_block_common" => [
			"emerald" => 2,
			"wheat" => 2,
			"wooden_hoe" => 2,
			"clay" => 2,
			"brick" => 2,
			"yellow_dye" => 2,
			"blue_dye" => 2,
			"light_blue_dye" => 2,
			"white_dye" => 2,
			"orange_dye" => 2,
			"red_candle" => 2,
			"green_candle" => 2,
			"purple_candle" => 2,
			"brown_candle" => 2,
			"magenta_stained_glass_pane" => 1,
			"pink_stained_glass_pane" => 1,
			"blue_stained_glass_pane" => 1,
			"light_blue_stained_glass_pane" => 1,
			"red_stained_glass_pane" => 1,
			"yellow_stained_glass_pane" => 1,
			"purple_stained_glass_pane" => 1,
			"spruce_hanging_sign" => 1,
			"oak_hanging_sign" => 1,
			"gold_nugget" => 1,
			"coal" => 1,
			"wheat_seeds" => 1,
			"beetroot_seeds" => 1,
			"deadbush" => 1,
			"flower_pot" => 1,
			"string" => 1,
			"lead" => 1,
		],
		"trail_ruins_brushable_block_rare" => [
			"howl_pottery_sherd" => 1,
			"sheaf_pottery_sherd" => 1,
			"heart_pottery_sherd" => 1,
			"heartbreak_pottery_sherd" => 1,
			"friend_pottery_sherd" => 1,
			"danger_pottery_sherd" => 1,
			"burn_pottery_sherd" => 1,
			"wayfinder_armor_trim_smithing_template" => 1,
			"raiser_armor_trim_smithing_template" => 1,
			"shaper_armor_trim_smithing_template" => 1,
			"host_armor_trim_smithing_template" => 1,
			"music_disc_relic" => 1,
		],
		"warm_ocean_ruins_brushable_block" => [
			"snort_pottery_sherd" => 1,
			"angler_pottery_sherd" => 1,
			"shelter_pottery_sherd" => 1,
			"iron_axe" => 1,
			"emerald" => 2,
			"wheat" => 2,
			"wooden_hoe" => 2,
			"coal" => 2,
			"gold_nugget" => 2,
			"sniffer_egg" => 1,
		],
	];

	/** AIR denotes a known empty table, null an unknown or unreadable table. */
	public static function resolve(string $table, ?int $seed) : ?Item{
		if(!str_starts_with($table, self::PREFIX) || !str_ends_with($table, ".json")){
			return null;
		}
		$name = substr($table, strlen(self::PREFIX), -5);
		$weights = self::WEIGHTS[$name] ?? null;
		if($weights === null){
			return null;
		}
		if($weights === []){
			return VanillaItems::AIR();
		}
		$random = new Randomizer(new PcgOneseq128XslRr64($seed === 0 ? null : $seed));
		$roll = $random->getInt(1, array_sum($weights));
		foreach($weights as $item => $weight){
			$roll -= $weight;
			if($roll <= 0){
				$meta = $item === "suspicious_stew" ? $random->getInt(0, 6) : 0;
				try{
					return GlobalItemDataHandlers::getDeserializer()->deserializeType(new SavedItemData("minecraft:" . $item, $meta));
				}catch(ItemTypeDeserializeException){
					// The vanilla loot tables name some block items without a Block NBT tag.
					return StringToItemParser::getInstance()->parse($item);
				}
			}
		}
		throw new \LogicException("Archaeology loot table did not contain the selected weight");
	}
}
