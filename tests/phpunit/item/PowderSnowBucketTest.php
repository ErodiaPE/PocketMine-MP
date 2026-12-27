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

namespace pocketmine\item;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\PlayerStubTrait;
use pocketmine\world\World;

class PowderSnowBucketTest extends TestCase{
	use PlayerStubTrait;

	/**
	 * @phpstan-return iterable<array{bool, ItemUseResult}>
	 */
	public static function placementProvider() : iterable{
		yield [true, ItemUseResult::SUCCESS];
		yield [false, ItemUseResult::NONE];
	}

	/**
	 * @dataProvider placementProvider
	 */
	public function testPlacement(bool $inWorld, ItemUseResult $expected) : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn($inWorld);
		$world->expects($inWorld ? self::once() : self::never())->method("setBlock");
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($world);

		$block = VanillaBlocks::AIR();
		$block->position($world, 0, 0, 0);
		$bucket = VanillaItems::POWDER_SNOW_BUCKET();
		$returnedItems = [];

		self::assertSame($expected, $bucket->onInteractBlock($player, $block, $block, Facing::UP, Vector3::zero(), $returnedItems));
		self::assertSame($inWorld ? 0 : 1, $bucket->getCount());
		self::assertCount($inWorld ? 1 : 0, $returnedItems);
	}
}
