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

namespace pocketmine\block;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\CompostChance;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class RedShrubTest extends TestCase{
	public function testFertilizerOnlySpreadsIntoSupportedAir() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$target = VanillaBlocks::WATER();
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($world, &$target) : Block{
			$block = $y === 63 ? VanillaBlocks::DIRT() : ($x === 1 ? clone $target : VanillaBlocks::STONE());
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("setBlock")->willReturnCallback(function(Vector3 $pos, Block $block) use (&$target) : void{
			self::assertTrue($pos->equals(new Vector3(1, 64, 0)));
			$target = $block;
		});
		$shrub = VanillaBlocks::RED_SHRUB();
		$shrub->position($world, 0, 64, 0);
		self::assertSame(65, CompostChance::get($shrub->asItem()));
		$item = VanillaItems::BONE_MEAL()->setCount(2);
		self::assertFalse($shrub->onInteract($item, Facing::UP, Vector3::zero()));
		self::assertSame(2, $item->getCount());
		$target = VanillaBlocks::AIR();
		self::assertTrue($shrub->onInteract($item, Facing::UP, Vector3::zero()));
		self::assertSame(BlockTypeIds::RED_SHRUB, $target->getTypeId());
		self::assertSame(1, $item->getCount());
	}
}
