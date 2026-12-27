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

use pocketmine\block\BlockTypeIds as Blocks;
use pocketmine\block\DoublePlant;
use pocketmine\block\Flower;
use pocketmine\block\Leaves;
use pocketmine\block\Sapling;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds as Items;

final class CompostChance{

	/** Returns the percentage chance for the item to raise a composter's fill level, or 0 if it can't be composted */
	public static function get(Item $item) : int{
		//items which place a different block (seeds, crops...) must be matched before blocks
		$chance = match($item->getTypeId()){
			Items::BEETROOT_SEEDS, Items::DRIED_KELP, Items::GLOW_BERRIES, Items::MELON_SEEDS,
			Items::PUMPKIN_SEEDS, Items::SWEET_BERRIES, Items::TORCHFLOWER_SEEDS, Items::WHEAT_SEEDS,
			Items::PITCHER_POD => 30,
			Items::MELON => 50,
			Items::APPLE, Items::BEETROOT, Items::CARROT, Items::POTATO, Items::WHEAT => 65,
			Items::BAKED_POTATO, Items::BREAD, Items::COOKIE => 85,
			Items::PUMPKIN_PIE => 100,
			default => 0
		};
		if($chance !== 0 || $item->isNull() || !$item->canBePlaced()){
			return $chance;
		}

		$block = $item->getBlock();
		if($block instanceof Leaves || $block instanceof Sapling){
			return $block->getTypeId() === Blocks::FLOWERING_AZALEA_LEAVES ? 50 : 30;
		}
		if($block instanceof Flower){
			return 65;
		}

		return match($block->getTypeId()){
			Blocks::TALL_GRASS, Blocks::HANGING_ROOTS, Blocks::MANGROVE_ROOTS, Blocks::PINK_PETALS,
			Blocks::SMALL_DRIPLEAF, Blocks::MANGROVE_PROPAGULE, Blocks::LEAF_LITTER, Blocks::MOSS_CARPET,
			Blocks::PALE_MOSS_CARPET, Blocks::SHORT_DRY_GRASS, Blocks::TALL_DRY_GRASS, Blocks::BUSH,
			Blocks::FIREFLY_BUSH, Blocks::PALE_HANGING_MOSS, Blocks::KELP, Blocks::SEAGRASS, Blocks::WILDFLOWERS => 30,
			Blocks::CACTUS, Blocks::DOUBLE_TALLGRASS, Blocks::SUGARCANE, Blocks::VINES, Blocks::TWISTING_VINES,
			Blocks::WEEPING_VINES, Blocks::NETHER_SPROUTS => 50,
			Blocks::AZALEA, Blocks::BIG_DRIPLEAF_HEAD, Blocks::BROWN_MUSHROOM, Blocks::RED_MUSHROOM,
			Blocks::MUSHROOM_STEM, Blocks::CARVED_PUMPKIN, Blocks::FERN, Blocks::LARGE_FERN, Blocks::LILY_PAD,
			Blocks::MELON, Blocks::PUMPKIN, Blocks::NETHER_WART, Blocks::SEA_PICKLE, Blocks::SPORE_BLOSSOM,
			Blocks::CRIMSON_FUNGUS, Blocks::WARPED_FUNGUS, Blocks::CRIMSON_ROOTS, Blocks::WARPED_ROOTS, Blocks::MOSS_BLOCK, Blocks::PALE_MOSS_BLOCK => 65,
			Blocks::BROWN_MUSHROOM_BLOCK, Blocks::RED_MUSHROOM_BLOCK, Blocks::FLOWERING_AZALEA, Blocks::HAY_BALE,
			Blocks::NETHER_WART_BLOCK, Blocks::WARPED_WART_BLOCK => 85,
			Blocks::CAKE => 100,
			//the remaining double plants are flowers
			default => $block instanceof DoublePlant ? 65 : 0
		};
	}
}
