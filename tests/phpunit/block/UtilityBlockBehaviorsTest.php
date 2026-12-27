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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\SlabType;
use pocketmine\block\utils\WallConnectionType;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\Dimension;
use pocketmine\world\World;

final class UtilityBlockBehaviorsTest extends TestCase{
	private World&MockObject $world;
	/** @var array<string, Block> */
	private array $blocks = [];

	protected function setUp() : void{
		$this->world = self::createMock(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturn(true);
		$this->world->method("getBlockAt")->willReturnCallback($this->getBlock(...));
		$this->world->method("getBlockStateIdAt")->willReturnCallback(
			fn(int $x, int $y, int $z) : int => ($this->blocks["$x:$y:$z"] ?? null)?->getStateId() ?? Block::EMPTY_STATE_ID
		);
		$this->world->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			$this->putBlock($block, $position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		});
	}

	private function putBlock(Block $block, int $x, int $y, int $z) : void{
		$block = clone $block;
		$block->position($this->world, $x, $y, $z);
		$this->blocks["$x:$y:$z"] = $block;
	}

	private function getBlock(int $x, int $y, int $z) : Block{
		$block = isset($this->blocks["$x:$y:$z"]) ? clone $this->blocks["$x:$y:$z"] : VanillaBlocks::AIR();
		$block->position($this->world, $x, $y, $z);
		return $block;
	}

	public function testLavaUsesItsWorldDimension() : void{
		$dimension = Dimension::NETHER;
		$this->world->method("getDimension")->willReturnCallback(static function() use (&$dimension) : Dimension{
			return $dimension;
		});
		$lava = VanillaBlocks::LAVA();
		self::assertSame(30, $lava->tickRate());
		self::assertSame(2, $lava->getFlowDecayPerBlock());
		$lava->position($this->world, 0, 60, 0);
		self::assertSame(10, $lava->tickRate());
		self::assertSame(1, $lava->getFlowDecayPerBlock());
		$dimension = Dimension::THE_END;
		self::assertSame(30, $lava->tickRate());
		self::assertSame(2, $lava->getFlowDecayPerBlock());
	}

	public function testWallUpdatesConnectionHeightWhenCoverChanges() : void{
		$this->putBlock(VanillaBlocks::COBBLESTONE_WALL(), 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 64, -1);
		$this->putBlock(VanillaBlocks::GLASS_PANE(), 0, 64, 1);
		foreach([VanillaBlocks::AIR(), VanillaBlocks::STONE_SLAB(), VanillaBlocks::STONE_SLAB()->setSlabType(SlabType::TOP), VanillaBlocks::AIR()] as $i => $cover){
			$this->putBlock($cover, 0, 65, 0);
			$this->getBlock(0, 64, 0)->onNearbyBlockChange();
			$wall = $this->getBlock(0, 64, 0);
			self::assertInstanceOf(Wall::class, $wall);
			$expected = $i === 1 ? WallConnectionType::TALL : WallConnectionType::SHORT;
			self::assertSame($expected, $wall->getConnection(Facing::NORTH));
			self::assertSame($expected, $wall->getConnection(Facing::SOUTH));
			self::assertFalse($wall->isPost());
			self::assertSame(65.5, $wall->getCollisionBoxes()[0]->maxY);
		}

		$this->putBlock(VanillaBlocks::TORCH(), 0, 65, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$wall = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(Wall::class, $wall);
		self::assertTrue($wall->isPost());
		self::assertSame(WallConnectionType::SHORT, $wall->getConnection(Facing::NORTH));
	}
}
