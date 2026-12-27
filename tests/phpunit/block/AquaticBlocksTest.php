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
use pocketmine\block\utils\EggCrackState;
use pocketmine\block\utils\SeagrassType;
use pocketmine\event\block\BlockGrowEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;
use function array_unique;

class AquaticBlocksTest extends TestCase{

	public function testStatesAreDistinct() : void{
		$ids = [];
		foreach(SeagrassType::cases() as $type){
			$ids[] = VanillaBlocks::SEAGRASS()->setSeagrassType($type)->getStateId();
		}
		self::assertCount(3, array_unique($ids));

		$ids = [];
		foreach(EggCrackState::cases() as $state){
			for($count = TurtleEgg::MIN_COUNT; $count <= TurtleEgg::MAX_COUNT; ++$count){
				$ids[] = VanillaBlocks::TURTLE_EGG()->setCrackState($state)->setCount($count)->getStateId();
			}
		}
		self::assertCount(12, array_unique($ids));
	}

	public function testCrackStagesEnd() : void{
		self::assertSame(EggCrackState::CRACKED, EggCrackState::NO_CRACKS->next());
		self::assertSame(EggCrackState::MAX_CRACKED, EggCrackState::CRACKED->next());
		self::assertNull(EggCrackState::MAX_CRACKED->next());
	}

	public function testSeagrassNeedsShears() : void{
		self::assertSame([], VanillaBlocks::SEAGRASS()->getDrops(VanillaItems::AIR()));
		self::assertCount(1, VanillaBlocks::SEAGRASS()->getDrops(VanillaItems::SHEARS()));
	}

	public function testKelpItem() : void{
		self::assertSame(BlockTypeIds::KELP, VanillaBlocks::KELP()->asItem()->getBlock()->getTypeId());
	}

	/**
	 * @param Block[] $blocks indexed by "x:y:z", anything else is air. setBlock() writes back into it.
	 */
	private function createWorld(array &$blocks) : World{
		$world = self::createStub(World::class);
		$get = function(int $x, int $y, int $z) use (&$blocks, $world) : Block{
			$block = clone ($blocks["$x:$y:$z"] ?? VanillaBlocks::AIR());
			$block->position($world, $x, $y, $z);
			return $block;
		};
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("getBlockAt")->willReturnCallback($get);
		$world->method("getBlock")->willReturnCallback(fn(Vector3 $pos) => $get($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		$world->method("setBlock")->willReturnCallback(function(Vector3 $pos, Block $block) use (&$blocks) : void{
			$blocks[$pos->getFloorX() . ":" . $pos->getFloorY() . ":" . $pos->getFloorZ()] = clone $block;
		});
		return $world;
	}

	public function testWaterSourceBecomesBubbleColumn() : void{
		foreach([
			[VanillaBlocks::SOUL_SAND(), false],
			[VanillaBlocks::MAGMA(), true],
			[VanillaBlocks::BUBBLE_COLUMN()->setDragDown(true), true]
		] as [$below, $dragDown]){
			$blocks = ["0:0:0" => $below, "0:1:0" => VanillaBlocks::WATER()];
			$world = $this->createWorld($blocks);
			$world->getBlockAt(0, 1, 0)->onNearbyBlockChange();

			$column = $blocks["0:1:0"];
			self::assertInstanceOf(BubbleColumn::class, $column);
			self::assertSame($dragDown, $column->isDragDown());
		}
	}

	public function testBrokenBubbleColumnLeavesWater() : void{
		$blocks = ["0:1:0" => VanillaBlocks::BUBBLE_COLUMN()];
		$this->createWorld($blocks)->getBlockAt(0, 1, 0)->onBreak(VanillaItems::AIR());

		self::assertSame(VanillaBlocks::WATER()->getStateId(), $blocks["0:1:0"]->getStateId());
	}

	public function testDoubleSeagrassGrowth() : void{
		$blocks = ["0:0:0" => VanillaBlocks::SEAGRASS(), "0:1:0" => VanillaBlocks::WATER()];
		$item = VanillaItems::BONE_MEAL();
		$this->createWorld($blocks)->getBlockAt(0, 0, 0)->onInteract($item, Facing::UP, Vector3::zero());

		self::assertTrue($item->isNull());
		foreach(["0:0:0" => SeagrassType::DOUBLE_BOTTOM, "0:1:0" => SeagrassType::DOUBLE_TOP] as $key => $type){
			$half = $blocks[$key];
			self::assertInstanceOf(Seagrass::class, $half);
			self::assertSame($type, $half->getSeagrassType());
		}
	}

	public function testCancelledSeagrassGrowthChangesNothing() : void{
		$blocks = ["0:0:0" => VanillaBlocks::SEAGRASS(), "0:1:0" => VanillaBlocks::WATER()];
		$item = VanillaItems::BONE_MEAL();
		$listener = new RegisteredListener(
			function(BlockGrowEvent $event) : void{
				//only veto the bottom half, the top one is asked first
				if($event->getBlock() instanceof Seagrass){
					$event->cancel();
				}
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(BlockGrowEvent::class);
		$handlers->register($listener);
		try{
			$this->createWorld($blocks)->getBlockAt(0, 0, 0)->onInteract($item, Facing::UP, Vector3::zero());
		}finally{
			$handlers->unregister($listener);
		}

		self::assertSame(1, $item->getCount());
		self::assertSame(VanillaBlocks::SEAGRASS()->getStateId(), $blocks["0:0:0"]->getStateId());
		self::assertSame(VanillaBlocks::WATER()->getStateId(), $blocks["0:1:0"]->getStateId());
	}
}
