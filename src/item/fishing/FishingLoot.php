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

namespace pocketmine\item\fishing;

use pocketmine\block\VanillaBlocks as Blocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\EnchantingHelper;
use pocketmine\item\enchantment\VanillaEnchantments as Enchantments;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems as Items;
use pocketmine\utils\Random;
use function array_sum;
use function max;
use function min;

/**
 * Fishing weights and loot functions from the Bedrock vanilla behavior pack's gameplay fishing tables.
 * @internal
 */
final class FishingLoot{

	/** @return array{fish: int, junk: int, treasure: int} */
	public static function getCategoryWeights(int $luckLevel) : array{
		// Cap the inputs where their corresponding weight reaches zero.
		$luckLevel = min(85, max($luckLevel, 0));
		return [
			"fish" => 85 - $luckLevel,
			"junk" => max(0, 10 - 2 * $luckLevel),
			"treasure" => 5 + 2 * $luckLevel
		];
	}

	public static function roll(Random $random, int $biomeId, int $luckLevel) : Item{
		$jungle = match($biomeId){
			BiomeIds::JUNGLE, BiomeIds::JUNGLE_HILLS, BiomeIds::JUNGLE_EDGE,
			BiomeIds::JUNGLE_MUTATED, BiomeIds::JUNGLE_EDGE_MUTATED,
			BiomeIds::BAMBOO_JUNGLE, BiomeIds::BAMBOO_JUNGLE_HILLS => true,
			default => false
		};
		$weights = self::getCategoryWeights($luckLevel);
		$category = $random->nextRange(1, array_sum($weights));
		if($category <= $weights["fish"]){
			return self::rollFish($random, $jungle);
		}
		if($category <= $weights["fish"] + $weights["junk"]){
			return self::rollJunk($random, $jungle);
		}
		return self::rollTreasure($random);
	}

	private static function rollFish(Random $random, bool $jungle) : Item{
		return self::pick($random, [
			[60, Items::RAW_FISH(...)],
			[$jungle ? 40 : 25, Items::RAW_SALMON(...)],
			[2, Items::CLOWNFISH(...)],
			[13, Items::PUFFERFISH(...)]
		]);
	}

	private static function rollJunk(Random $random, bool $jungle) : Item{
		$entries = [
			[10, fn() => self::damage($random, Items::LEATHER_BOOTS(), 10)],
			[10, Items::LEATHER(...)],
			[10, Items::BONE(...)],
			[10, Items::POTION(...)],
			[5, Items::STRING(...)],
			[2, fn() => self::damage($random, Items::FISHING_ROD(), 10)],
			[10, Items::BOWL(...)],
			[5, Items::STICK(...)],
			[$jungle ? 1 : 2, fn() => Items::INK_SAC()->setCount(10)],
			[10, fn() => Blocks::TRIPWIRE_HOOK()->asItem()],
			[10, Items::ROTTEN_FLESH(...)]
		];
		if($jungle){
			$entries[] = [10, Items::BAMBOO(...)];
			$entries[] = [10, Items::COCOA_BEANS(...)];
		}else{
			$entries[] = [17, fn() => Blocks::LILY_PAD()->asItem()];
		}
		return self::pick($random, $entries);
	}

	private static function rollTreasure(Random $random) : Item{
		return self::pick($random, [
			[5, Items::NAUTILUS_SHELL(...)],
			[5, Items::NAME_TAG(...)],
			[5, Items::SADDLE(...)],
			[5, fn() => EnchantingHelper::enchantLoot($random, self::damage($random, Items::BOW(), 75), 30)],
			[5, fn() => EnchantingHelper::enchantLoot($random, self::damage($random, Items::FISHING_ROD(), 75), 30)],
			[6, fn() => EnchantingHelper::enchantLoot($random, Items::BOOK(), 30, [
				Enchantments::SOUL_SPEED(), Enchantments::SWIFT_SNEAK(), Enchantments::WIND_BURST()
			])]
		]);
	}

	private static function damage(Random $random, Durable $item, int $minimumDamagePercent) : Item{
		$durability = $item->getMaxDurability();
		return $item->setDamage($random->nextRange((int) ($durability * $minimumDamagePercent / 100), $durability - 1));
	}

	/** @param non-empty-list<array{int, \Closure() : Item}> $entries */
	private static function pick(Random $random, array $entries) : Item{
		$total = 0;
		foreach($entries as [$weight]){
			$total += $weight;
		}
		$roll = $random->nextRange(1, $total);
		foreach($entries as [$weight, $factory]){
			$roll -= $weight;
			if($roll <= 0){
				return $factory();
			}
		}
		throw new \LogicException("Fishing loot weights must add up to a positive number");
	}
}
