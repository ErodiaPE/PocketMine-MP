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
}
