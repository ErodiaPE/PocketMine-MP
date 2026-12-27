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
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function mt_srand;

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

	public function testVineDensitySpansNegativeChunkAndSubChunkBoundaries() : void{
		$this->world->method("getMinY")->willReturn(-64);
		$this->world->method("getMaxY")->willReturn(320);
		$this->world->expects(self::never())->method("loadChunk");
		$chunks = [];
		foreach([[-1, -1], [0, -1], [-1, 0]] as [$x, $z]){
			$chunks[World::chunkHash($x, $z)] = new Chunk([], true);
		}
		$this->world->method("getChunk")->willReturnCallback(static fn(int $x, int $z) : ?Chunk => $chunks[World::chunkHash($x, $z)] ?? null);
		$vine = VanillaBlocks::VINES()->setFace(Facing::NORTH, true);
		$vine->position($this->world, -1, 0, -1);
		$check = new \ReflectionMethod(Vine::class, "isGrowthAreaCrowded");
		// Four vines inside the search box and one past each of its three limits.
		foreach([[-1, 0, -1], [-5, -1, -5], [3, 1, -1], [-1, 0, 3], [4, 0, -1], [-1, -2, -1], [-1, 0, -6]] as [$x, $y, $z]){
			$chunks[World::chunkHash($x >> 4, $z >> 4)]->setBlockStateId($x & 15, $y, $z & 15, $vine->getStateId());
		}
		self::assertFalse($check->invoke($vine));
		$chunks[World::chunkHash(-1, 0)]->setBlockStateId(11, -1, 3, $vine->getStateId());
		self::assertTrue($check->invoke($vine));
	}

	public function testVineCopiesItsFaceDownIntoLoadedTerrain() : void{
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$vine = VanillaBlocks::VINES()->setFace(Facing::NORTH, true);
		$this->putBlock($vine, 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 64, -1);
		mt_srand(139); // Spread roll, down, copy face.
		try{
			$this->getBlock(0, 64, 0)->onRandomTick();
		}finally{
			mt_srand();
		}

		$growth = $this->getBlock(0, 63, 0);
		self::assertInstanceOf(Vine::class, $growth);
		self::assertTrue($growth->hasFace(Facing::NORTH));
	}

	public function testVineSpreadDoesNotLoadDestination() : void{
		$this->world->method("isInLoadedTerrain")->willReturn(false);
		$this->world->expects(self::never())->method("setBlock");
		$this->putBlock(VanillaBlocks::VINES()->setFace(Facing::NORTH, true), 15, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 15, 64, -1);
		$this->putBlock(VanillaBlocks::STONE(), 16, 64, -1);
		mt_srand(41); // Spread roll, east across the chunk boundary.
		try{
			$this->getBlock(15, 64, 0)->onRandomTick();
		}finally{
			mt_srand();
		}
	}

	public function testVineSpreadsSidewaysAlongASupportingBlock() : void{
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$this->putBlock(VanillaBlocks::VINES()->setFace(Facing::NORTH, true), 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 64, -1);
		$this->putBlock(VanillaBlocks::STONE(), 1, 64, -1);
		mt_srand(41); // Spread roll, east.
		try{
			$this->getBlock(0, 64, 0)->onRandomTick();
		}finally{
			mt_srand();
		}

		$growth = $this->getBlock(1, 64, 0);
		self::assertInstanceOf(Vine::class, $growth);
		self::assertSame([Facing::NORTH => Facing::NORTH], $growth->getFaces());
	}

	public function testBorderConnectionsSurviveUnloadButReactToActualSupportRemoval() : void{
		$this->world->method("isInLoadedTerrain")->willReturnCallback(
			fn(Vector3 $position) : bool => $position->getFloorX() < 16 || isset($this->blocks["16:64:0"])
		);
		$this->world->expects(self::once())->method("useBreakOn");
		$this->putBlock(VanillaBlocks::VINES()->setFace(Facing::EAST, true), 15, 64, 0);
		$this->putBlock(VanillaBlocks::COBBLESTONE_WALL()->setConnection(Facing::EAST, WallConnectionType::SHORT), 15, 66, 0);
		$this->getBlock(15, 64, 0)->onNearbyBlockChange();
		$this->getBlock(15, 66, 0)->onNearbyBlockChange();
		$wall = $this->getBlock(15, 66, 0);
		self::assertInstanceOf(Wall::class, $wall);
		self::assertSame(WallConnectionType::SHORT, $wall->getConnection(Facing::EAST));
		$this->putBlock(VanillaBlocks::STONE_SLAB(), 16, 64, 0);
		$this->getBlock(15, 64, 0)->onNearbyBlockChange();
		$this->putBlock(VanillaBlocks::AIR(), 16, 64, 0);
		$this->getBlock(15, 64, 0)->onNearbyBlockChange();
		$wall->onNearbyBlockChange();
		self::assertNull($wall->getConnection(Facing::EAST));
	}

	public function testCeilingVineBreaksWhenItsSupportDisappears() : void{
		$this->world->expects(self::once())->method("useBreakOn");
		$this->putBlock(VanillaBlocks::VINES(), 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 65, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$this->putBlock(VanillaBlocks::AIR(), 0, 65, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
	}
}
