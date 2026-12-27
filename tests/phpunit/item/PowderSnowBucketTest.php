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
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerBucketEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\Hand;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;

class PowderSnowBucketTest extends TestCase{
	use PlayerStubTrait;

	public function testOffHandFillAndEmptyEvents() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($world);
		$player->method("getInteractionHand")->willReturn(Hand::OFFHAND);
		$air = VanillaBlocks::AIR();
		$air->position($world, 0, 0, 0);
		$snow = VanillaBlocks::POWDER_SNOW();
		$snow->position($world, 0, 1, 0);
		$world->method("getBlockStateIdAt")->willReturnMap([
			[0, 0, 0, $air->getStateId()],
			[0, 1, 0, $snow->getStateId()],
		]);
		$world->method("getBlockAt")->willReturnMap([
			[0, 0, 0, true, true, $air],
			[0, 1, 0, true, true, $snow],
		]);
		$list = HandlerListManager::global()->getListFor(PlayerBucketEvent::class);
		$hands = [];
		$listener = new RegisteredListener(static function(PlayerBucketEvent $event) use (&$hands) : void{
			$hands[] = $event->getHand();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("bucket hand"));
		$list->register($listener);
		try{
			$filled = [];
			self::assertSame(ItemUseResult::SUCCESS, VanillaItems::BUCKET()->onInteractBlock($player, $air, $snow, Facing::UP, Vector3::zero(), $filled));
			$empty = [];
			self::assertSame(ItemUseResult::SUCCESS, $filled[0]->onInteractBlock($player, $air, $air, Facing::UP, Vector3::zero(), $empty));
			self::assertSame([Hand::OFFHAND, Hand::OFFHAND], $hands);
		}finally{
			$list->unregister($listener);
		}
	}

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
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);

		$block = VanillaBlocks::AIR();
		$block->position($world, 0, 0, 0);
		$world->method("getBlockStateIdAt")->willReturn($inWorld ? $block->getStateId() : null);
		$world->method("getBlockAt")->willReturn($block);
		$bucket = VanillaItems::POWDER_SNOW_BUCKET();
		$returnedItems = [];

		self::assertSame($expected, $bucket->onInteractBlock($player, $block, $block, Facing::UP, Vector3::zero(), $returnedItems));
		self::assertSame($inWorld ? 0 : 1, $bucket->getCount());
		self::assertCount($inWorld ? 1 : 0, $returnedItems);
	}
}
