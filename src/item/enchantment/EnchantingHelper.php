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

namespace pocketmine\item\enchantment;

use pocketmine\block\BlockTypeIds;
use pocketmine\item\enchantment\AvailableEnchantmentRegistry as EnchantmentRegistry;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems as Items;
use pocketmine\utils\Limits;
use pocketmine\utils\Random;
use pocketmine\world\Position;
use function abs;
use function array_filter;
use function chr;
use function count;
use function floor;
use function in_array;
use function intdiv;
use function max;
use function min;
use function mt_rand;
use function ord;
use function round;

/**
 * Helper methods used for enchanting using the enchanting table.
 */
final class EnchantingHelper{
	private const MAX_BOOKSHELF_COUNT = 15;

	private function __construct(){
		//NOOP
	}

	/**
	 * Generates a new random seed for enchant option randomization.
	 */
	public static function generateSeed() : int{
		return mt_rand(Limits::INT32_MIN, Limits::INT32_MAX);
	}

	/**
	 * @param EnchantmentInstance[] $enchantments
	 */
	public static function enchantItem(Item $item, array $enchantments) : Item{
		$resultItem = $item->getTypeId() === ItemTypeIds::BOOK ? Items::ENCHANTED_BOOK() : clone $item;

		foreach($enchantments as $enchantment){
			$resultItem->addEnchantment($enchantment);
		}

		return $resultItem;
	}

	/**
	 * @return EnchantingOption[]
	 */
	public static function generateOptions(Position $tablePos, Item $input, int $seed) : array{
		if($input->isNull()){
			return [];
		}
		$types = EnchantmentRegistry::getInstance()->getPrimaryEnchantmentsForItem($input);
		if(count($types) === 0){
			return [];
		}

		$random = new Random($seed);

		$bookshelfCount = self::countBookshelves($tablePos);
		$baseRequiredLevel = $random->nextRange(1, 8) + ($bookshelfCount >> 1) + $random->nextRange(0, $bookshelfCount);
		$topRequiredLevel = (int) floor(max($baseRequiredLevel / 3, 1));
		$middleRequiredLevel = (int) floor($baseRequiredLevel * 2 / 3 + 1);
		$bottomRequiredLevel = max($baseRequiredLevel, $bookshelfCount * 2);

		return [
			self::createOption($random, $input, $topRequiredLevel, $types),
			self::createOption($random, $input, $middleRequiredLevel, $types),
			self::createOption($random, $input, $bottomRequiredLevel, $types),
		];
	}

	private static function countBookshelves(Position $tablePos) : int{
		$bookshelfCount = 0;
		$world = $tablePos->getWorld();

		for($x = -2; $x <= 2; $x++){
			for($z = -2; $z <= 2; $z++){
				// We only check blocks at a distance of 2 blocks from the enchanting table
				if(abs($x) !== 2 && abs($z) !== 2){
					continue;
				}

				// Ensure the space between the bookshelf stack at this X/Z and the enchanting table is empty
				for($y = 0; $y <= 1; $y++){
					// Calculate the coordinates of the space between the bookshelf and the enchanting table
					$spaceX = max(min($x, 1), -1);
					$spaceZ = max(min($z, 1), -1);
					$spaceBlock = $world->getBlock($tablePos->add($spaceX, $y, $spaceZ));
					if($spaceBlock->getTypeId() !== BlockTypeIds::AIR){
						continue 2;
					}
				}

				// Finally, check the number of bookshelves at the current position
				for($y = 0; $y <= 1; $y++){
					$block = $world->getBlock($tablePos->add($x, $y, $z));
					if($block->getTypeId() === BlockTypeIds::BOOKSHELF){
						$bookshelfCount++;
						if($bookshelfCount === self::MAX_BOOKSHELF_COUNT){
							return $bookshelfCount;
						}
					}
				}
			}
		}

		return $bookshelfCount;
	}

	/**
	 * @param Enchantment[] $types
	 */
	private static function createOption(Random $random, Item $inputItem, int $requiredXpLevel, array $types) : EnchantingOption{
		$enchantments = self::rollEnchantments($random, $inputItem, $requiredXpLevel, $types);
		if(count($enchantments) === 0){
			// Keep the row in place so later rows retain their level and lapis costs.
			return new EnchantingOption(0, "", []);
		}
		return new EnchantingOption($requiredXpLevel, self::getRandomOptionName($random), $enchantments);
	}

	/**
	 * Enchants generated loot with both primary and secondary enchantments.
	 * @param Enchantment[] $excludedEnchantments
	 */
	public static function enchantLoot(Random $random, Item $item, int $xpLevel, array $excludedEnchantments = []) : Item{
		$candidates = array_filter(
			EnchantmentRegistry::getInstance()->getAllEnchantmentsForItem($item),
			fn(Enchantment $enchantment) => !in_array($enchantment, $excludedEnchantments, true)
		);
		return self::enchantItem($item, self::rollEnchantments($random, $item, $xpLevel, $candidates));
	}

	/**
	 * @param Enchantment[] $types
	 * @return EnchantmentInstance[]
	 * @phpstan-return list<EnchantmentInstance>
	 */
	private static function rollEnchantments(Random $random, Item $inputItem, int $requiredXpLevel, array $types) : array{
		$enchantingPower = $requiredXpLevel;

		$enchantability = $inputItem->getEnchantability();
		$enchantingPower = $enchantingPower + $random->nextRange(0, $enchantability >> 2) + $random->nextRange(0, $enchantability >> 2) + 1;
		// Random bonus for enchanting power between 0.85 and 1.15
		$bonus = 1 + $random->nextSignedFloat() * 0.15;
		$enchantingPower = (int) round($enchantingPower * $bonus);

		$availableEnchantments = self::getAvailableEnchantments($enchantingPower, $types);
		$first = self::takeRandomWeightedEnchantment($random, $availableEnchantments);
		if($first === null){
			return [];
		}
		$resultEnchantments = [$first];

		// Bedrock's extra rolls lose about a fifth of their power per attempt.
		// Incompatible draws consume an attempt without granting an enchantment.
		while(count($availableEnchantments) > 0 && $random->nextBoundedInt(50) <= $enchantingPower){
			$candidate = self::takeRandomWeightedEnchantment($random, $availableEnchantments);
			if($candidate === null){
				break;
			}
			$enchantingPower -= intdiv($enchantingPower, 5);
			foreach($resultEnchantments as $chosen){
				if(!$candidate->getType()->isCompatibleWith($chosen->getType())){
					continue 2;
				}
			}
			$resultEnchantments[] = $candidate;
		}

		return $resultEnchantments;
	}

	/**
	 * @param Enchantment[] $types
	 * @return EnchantmentInstance[]
	 * @phpstan-return list<EnchantmentInstance>
	 */
	private static function getAvailableEnchantments(int $enchantingPower, array $types) : array{
		$list = [];

		foreach($types as $enchantment){
			for($lvl = $enchantment->getMaxLevel(); $lvl > 0; $lvl--){
				if($enchantingPower >= $enchantment->getMinEnchantingPower($lvl) &&
					$enchantingPower <= $enchantment->getMaxEnchantingPower($lvl)
				){
					$list[] = new EnchantmentInstance($enchantment, $lvl);
					break;
				}
			}
		}

		return $list;
	}

	/**
	 * @param EnchantmentInstance[] $enchantments
	 * @phpstan-param array<int, EnchantmentInstance> $enchantments
	 */
	private static function takeRandomWeightedEnchantment(Random $random, array &$enchantments) : ?EnchantmentInstance{
		if(count($enchantments) === 0){
			return null;
		}

		$totalWeight = 0;
		foreach($enchantments as $enchantment){
			$totalWeight += $enchantment->getType()->getRarity();
		}

		$randomWeight = $random->nextRange(1, $totalWeight);

		foreach($enchantments as $key => $enchantment){
			$randomWeight -= $enchantment->getType()->getRarity();

			if($randomWeight <= 0){
				unset($enchantments[$key]);
				return $enchantment;
			}
		}

		return null;
	}

	private static function getRandomOptionName(Random $random) : string{
		$name = "";
		for($i = $random->nextRange(5, 15); $i > 0; $i--){
			$name .= chr($random->nextRange(ord("a"), ord("z")) & 0xff);
		}

		return $name;
	}
}
