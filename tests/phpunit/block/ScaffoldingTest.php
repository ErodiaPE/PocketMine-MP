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
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\PlayerStubTrait;
use pocketmine\world\World;
use function iterator_to_array;

class ScaffoldingTest extends TestCase{
	use PlayerStubTrait;

	private World $world;
	/** @var Block[] indexed by "x:y:z", anything else is air */
	private array $blocks = [];

	protected function setUp() : void{
		$this->world = self::createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isChunkLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturnCallback(fn(int $x, int $y, int $z) : bool => $y >= 0 && $y < 16);
		$this->world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) : Block{
			$block = clone ($this->blocks["$x:$y:$z"] ?? VanillaBlocks::AIR());
			$block->position($this->world, $x, $y, $z);
			return $block;
		});
		$this->blocks = ["0:0:0" => VanillaBlocks::STONE(), "0:1:0" => VanillaBlocks::SCAFFOLDING()];
	}

	/**
	 * Mimics the two placement attempts made by World::useItemOn() and returns the positions placed.
	 *
	 * @return string[]
	 */
	private function useOn(Vector3 $clicked, int $face, float $clickY, bool $sneaking = false) : array{
		$player = self::createPlayerStub();
		$player->method("isSneakPressed")->willReturn($sneaking);
		$player->method("getHorizontalFacing")->willReturn(Facing::EAST);

		$item = VanillaBlocks::SCAFFOLDING()->asItem();
		$blockClicked = $this->world->getBlockAt($clicked->getFloorX(), $clicked->getFloorY(), $clicked->getFloorZ());
		$clickVector = new Vector3(0.5, $clickY, 0.5);
		$tx = $item->getPlacementTransaction($blockClicked, $blockClicked, Facing::UP, $clickVector, $player) ??
			$item->getPlacementTransaction($blockClicked->getSide($face), $blockClicked, $face, $clickVector, $player);

		$result = [];
		foreach($tx === null ? [] : iterator_to_array($tx->getBlocks(), false) as [$x, $y, $z, $_]){
			$result[] = "$x:$y:$z";
		}
		return $result;
	}

	public function testNormalPlacement() : void{
		$this->blocks["5:0:0"] = VanillaBlocks::STONE();
		self::assertSame(["5:1:0"], $this->useOn(new Vector3(5, 0, 0), Facing::UP, 1.0));
	}

	public function testExtendUp() : void{
		$this->blocks["0:2:0"] = VanillaBlocks::SCAFFOLDING();
		self::assertSame(["0:3:0"], $this->useOn(new Vector3(0, 1, 0), Facing::NORTH, 0.5));
	}

	public function testExtendSideways() : void{
		$this->blocks["1:1:0"] = VanillaBlocks::SCAFFOLDING();
		self::assertSame(["2:1:0"], $this->useOn(new Vector3(0, 1, 0), Facing::UP, 1.0));
	}

	public function testSidewaysLimit() : void{
		for($x = 1; $x <= Scaffolding::MAX_STABILITY; $x++){
			$this->blocks["$x:1:0"] = VanillaBlocks::SCAFFOLDING();
		}
		self::assertSame([], $this->useOn(new Vector3(0, 1, 0), Facing::UP, 1.0));
	}

	public function testBlockedAndWorldHeight() : void{
		$this->blocks["0:2:0"] = VanillaBlocks::STONE();
		self::assertSame([], $this->useOn(new Vector3(0, 1, 0), Facing::NORTH, 0.5));

		for($y = 2; $y < 16; $y++){
			$this->blocks["0:$y:0"] = VanillaBlocks::SCAFFOLDING();
		}
		self::assertSame([], $this->useOn(new Vector3(0, 1, 0), Facing::NORTH, 0.5));
	}

	public function testSneakingPlacesAgainstFace() : void{
		self::assertSame(["0:1:-1"], $this->useOn(new Vector3(0, 1, 0), Facing::NORTH, 0.5, true));
	}
}
