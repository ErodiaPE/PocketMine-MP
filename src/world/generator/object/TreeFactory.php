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

namespace pocketmine\world\generator\object;

use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;

final class TreeFactory{

	/**
	 * @param TreeType|null $type  default oak
	 * @param bool          $large 2x2 variant of spruce and jungle; dark oak and pale oak are always 2x2
	 */
	public static function get(Random $random, ?TreeType $type = null, bool $large = false, bool $fromSapling = false) : Tree{
		return match($type){
			null, TreeType::OAK => $random->nextBoundedInt(10) === 0 ? new BigOakTree() : new OakTree(vines: $fromSapling && $random->nextBoundedInt(20) === 0),
			TreeType::SPRUCE => $large ? new MegaSpruceTree(pine: $random->nextBoolean()) : new SpruceTree(pine: !$fromSapling && $random->nextBoolean(), vines: $fromSapling && $random->nextBoundedInt(20) === 0),
			TreeType::JUNGLE => $large ? new MegaJungleTree() : new JungleTree(vines: $fromSapling && $random->nextBoundedInt(20) === 0),
			TreeType::ACACIA => new AcaciaTree(),
			TreeType::DARK_OAK => new DarkOakTree(VanillaBlocks::DARK_OAK_LOG(), VanillaBlocks::DARK_OAK_LEAVES(), vines: $fromSapling && $random->nextBoundedInt(20) === 0),
			TreeType::PALE_OAK => new DarkOakTree(VanillaBlocks::PALE_OAK_LOG(), VanillaBlocks::PALE_OAK_LEAVES()),
			TreeType::CHERRY => new CherryTree(),
			TreeType::POPLAR => new PoplarTree(match($random->nextBoundedInt(3)){
				0 => VanillaBlocks::RED_POPLAR_LEAVES(),
				1 => VanillaBlocks::ORANGE_POPLAR_LEAVES(),
				default => VanillaBlocks::YELLOW_POPLAR_LEAVES()
			}),
			TreeType::MANGROVE => new MangroveTree(tall: $random->nextFloat() >= 0.15),
			TreeType::BIRCH => new BirchTree(!$fromSapling && $random->nextBoundedInt(39) === 0),
			TreeType::AZALEA => new AzaleaTree(),
			TreeType::CRIMSON => new NetherTree(VanillaBlocks::CRIMSON_STEM(), VanillaBlocks::NETHER_WART_BLOCK(), VanillaBlocks::SHROOMLIGHT(), ($random->nextBoundedInt(9) + 4) * ($random->nextBoundedInt(12) === 0 ? 2 : 1), hasVines: true, huge: $random->nextFloat() < 0.06),
			TreeType::WARPED => new NetherTree(VanillaBlocks::WARPED_STEM(), VanillaBlocks::WARPED_WART_BLOCK(), VanillaBlocks::SHROOMLIGHT(), ($random->nextBoundedInt(9) + 4) * ($random->nextBoundedInt(12) === 0 ? 2 : 1), hasVines: false, huge: $random->nextFloat() < 0.06),
		};
	}
}
