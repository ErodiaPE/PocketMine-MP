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
use pocketmine\block\tile\PistonArm;
use pocketmine\block\tile\Tile;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class PistonMovementTest extends TestCase{
	private Piston $piston;
	private PistonArm $arm;
	private World $world;
	/** @var array<string, Block> */
	private array $blocks = [];
	/** @var array<string, Tile> */
	private array $tiles = [];
	/** @var int[] */
	private array $delays = [];
	private int $lastLoadedChunk = 0;

	private function setupPiston(bool $sticky = false, int $x = 0) : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturnCallback(static fn(int $x, int $y, int $z) : bool => $y >= 0 && $y < 256);
		$world->method("isChunkLoaded")->willReturnCallback(fn(int $x, int $z) : bool => $x <= $this->lastLoadedChunk);
		$world->method("isInLoadedTerrain")->willReturnCallback(static fn(Vector3 $pos) : bool => $world->isChunkLoaded($pos->getFloorX() >> 4, $pos->getFloorZ() >> 4));
		$world->method("getBlockAt")->willReturnCallback(fn(int $x, int $y, int $z) : Block => $this->blocks["$x:$y:$z"] ?? VanillaBlocks::AIR());
		$world->method("getBlock")->willReturnCallback(static fn(Vector3 $pos) : Block => $world->getBlockAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		$world->method("setBlockAt")->willReturnCallback(function(int $x, int $y, int $z, Block $block) : void{
			$this->putBlock($block, $x, $y, $z);
		});
		$world->method("scheduleDelayedBlockUpdate")->willReturnCallback(function(Vector3 $pos, int $delay) : void{
			$this->delays[] = $delay;
		});
		$this->world = $world;
		$this->piston = ($sticky ? VanillaBlocks::STICKY_PISTON() : VanillaBlocks::PISTON())->setFacing(Facing::EAST);
		$this->piston->position($world, $x, 64, 0);
		$this->arm = new PistonArm($world, $this->piston->getPosition());
		$this->tiles["$x:64:0"] = $this->arm;
		$world->method("getTileAt")->willReturnCallback(fn(int $x, int $y, int $z) : ?Tile => $this->tiles["$x:$y:$z"] ?? null);
		$world->method("getTile")->willReturnCallback(static fn(Vector3 $pos) : ?Tile => $world->getTileAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		$this->blocks["$x:64:0"] = $this->piston;
	}

	private function putBlock(Block $block, int $x, int $y = 64, int $z = 0) : void{
		$block = clone $block;
		$block->position($this->world, $x, $y, $z);
		$this->blocks["$x:$y:$z"] = $block;
	}

	private function blockAt(int $x, int $y = 64, int $z = 0) : Block{
		return $this->world->getBlockAt($x, $y, $z);
	}

	private function drive(int $power) : void{
		$this->piston->onRedstoneUpdate($power);
		$this->piston->onScheduledUpdate();
	}

	public function testNormalPistonMovesTwelveBlocksAndLeavesThemOnRetraction() : void{
		$this->setupPiston();
		$this->putBlock(VanillaBlocks::COBBLESTONE(), 1);
		for($x = 2; $x <= 12; ++$x){
			$this->putBlock(VanillaBlocks::STONE(), $x);
		}
		$this->piston->onRedstoneUpdate(15);
		self::assertSame([2], $this->delays);
		self::assertSame(BlockTypeIds::COBBLESTONE, $this->blockAt(1)->getTypeId());
		$this->piston->onScheduledUpdate();
		self::assertInstanceOf(PistonArmCollision::class, $this->blockAt(1));
		self::assertSame(BlockTypeIds::COBBLESTONE, $this->blockAt(2)->getTypeId());
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(13)->getTypeId());
		self::assertSame(2, $this->arm->getSpawnCompound()->getByte("State"));
		$this->drive(10);
		self::assertSame([2], $this->delays);
		$this->drive(0);
		self::assertInstanceOf(Air::class, $this->blockAt(1));
		self::assertSame(BlockTypeIds::COBBLESTONE, $this->blockAt(2)->getTypeId());
		self::assertSame(0, $this->arm->getSpawnCompound()->getByte("State"));
	}

	public function testStandaloneCubesKeepTheirStateButCannotPushObsidian() : void{
		$this->setupPiston();
		$blocks = [VanillaBlocks::REDSTONE(), VanillaBlocks::GRASS(), VanillaBlocks::REDSTONE_LAMP()->setLit(true)];
		foreach($blocks as $offset => $block){
			$this->putBlock($block, $offset + 1);
		}
		$this->putBlock(VanillaBlocks::OBSIDIAN(), 4);
		$this->drive(15);
		self::assertSame(BlockTypeIds::REDSTONE, $this->blockAt(1)->getTypeId());
		$this->putBlock(VanillaBlocks::AIR(), 4);
		$this->drive(15);
		self::assertInstanceOf(PistonArmCollision::class, $this->blockAt(1));
		foreach($blocks as $offset => $block){
			self::assertSame($block->getStateId(), $this->blockAt($offset + 2)->getStateId());
		}
	}

	public function testTooManyBlocksDoNotMove() : void{
		$this->setupPiston(false, 2);
		for($x = 3; $x <= 15; ++$x){
			$this->putBlock(VanillaBlocks::STONE(), $x);
		}
		$this->lastLoadedChunk = 1;
		$this->drive(15);
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(3)->getTypeId());
		self::assertInstanceOf(Air::class, $this->blockAt(16));
	}

	public function testUnloadedDestinationDoesNotMove() : void{
		$this->setupPiston(false, 14);
		$this->putBlock(VanillaBlocks::STONE(), 15);
		$this->drive(15);
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(15)->getTypeId());
		self::assertInstanceOf(Air::class, $this->blockAt(16));
	}

	public function testStickyPistonMovesAdherentBlocksButHoneyDoesNotStickToSlime() : void{
		$this->setupPiston(true);
		$this->putBlock(VanillaBlocks::SLIME(), 1);
		$this->putBlock(VanillaBlocks::STONE(), 1, 65);
		$this->putBlock(VanillaBlocks::HONEY_BLOCK(), 1, 64, 1);
		$this->drive(15);
		self::assertInstanceOf(StickyPistonArmCollision::class, $this->blockAt(1));
		self::assertInstanceOf(Slime::class, $this->blockAt(2));
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(2, 65)->getTypeId());
		self::assertInstanceOf(HoneyBlock::class, $this->blockAt(1, 64, 1));
		$this->drive(0);
		self::assertInstanceOf(Slime::class, $this->blockAt(1));
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(1, 65)->getTypeId());
		self::assertInstanceOf(Air::class, $this->blockAt(2, 65));
	}

	public function testContainerBlocksPushAndStickyPistonRetractsWithoutPullingIt() : void{
		$this->setupPiston(true);
		$this->putBlock(VanillaBlocks::STONE(), 1);
		$this->putBlock(VanillaBlocks::CHEST(), 2);
		$this->drive(15);
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(1)->getTypeId());
		self::assertInstanceOf(Chest::class, $this->blockAt(2));
		$this->putBlock(VanillaBlocks::AIR(), 1);
		$this->drive(15);
		self::assertInstanceOf(StickyPistonArmCollision::class, $this->blockAt(1));
		$this->drive(0);
		self::assertInstanceOf(Air::class, $this->blockAt(1));
		self::assertInstanceOf(Chest::class, $this->blockAt(2));
	}

	public function testUnexpectedTileOnAnAirDestinationPreventsExtension() : void{
		$this->setupPiston();
		$this->putBlock(VanillaBlocks::STONE(), 1);
		$tile = new PistonArm($this->world, new Vector3(2, 64, 0));
		$this->tiles["2:64:0"] = $tile;
		$this->drive(15);
		self::assertSame(BlockTypeIds::STONE, $this->blockAt(1)->getTypeId());
		self::assertInstanceOf(Air::class, $this->blockAt(2));
		self::assertSame($tile, $this->world->getTileAt(2, 64, 0));
	}

	public function testPowerLostBeforeScheduledTickCancelsExtension() : void{
		$this->setupPiston();
		$this->piston->onRedstoneUpdate(15);
		$this->piston->onRedstoneUpdate(0);
		$this->piston->onScheduledUpdate();
		self::assertInstanceOf(Air::class, $this->blockAt(1));
	}
}
