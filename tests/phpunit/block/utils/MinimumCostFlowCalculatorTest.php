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

namespace pocketmine\block\utils;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\world\World;
use function strpos;

final class MinimumCostFlowCalculatorTest extends TestCase{

	/**
	 * @param string[] $map # = wall, o = hole, S = origin, everything else is flat
	 * @phpstan-param list<string> $map
	 *
	 * @return int[]
	 */
	private function calculate(array $map, int $decayPerBlock) : array{
		$stone = VanillaBlocks::STONE();
		$air = VanillaBlocks::AIR();
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["getBlockAt", "isInWorld"])->getMock();
		$world->method("isInWorld")->willReturn(true);
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($map, $stone, $air) : Block{
			$cell = $map[$z][$x] ?? "#";
			return $y === 1 ? ($cell === "#" ? $stone : $air) : ($cell === "o" ? $air : $stone);
		});
		$calculator = new MinimumCostFlowCalculator($world, $decayPerBlock, fn(Block $block) => $block->canBeFlowedInto());
		foreach($map as $z => $row){
			if(($x = strpos($row, "S")) !== false){
				return $calculator->getOptimalFlowDirections($x, 1, $z);
			}
		}
		self::fail("No origin");
	}

	public function testFlowsToClosestHole() : void{
		$all = Facing::HORIZONTAL;
		self::assertSame($all, $this->calculate([".........", ".........", ".........", ".........", "....S....", ".........", ".........", ".........", "........."], 1));
		self::assertSame([Facing::EAST], $this->calculate(["#####", "#S.o#", "#...#", "#####"], 1));
		self::assertSame([Facing::WEST], $this->calculate(["#########", "o...S...#", "#########"], 1));
		//the straight way is blocked, so it has to go around it
		self::assertSame([Facing::SOUTH], $this->calculate(["######", "#S#..#", "#..o.#", "######"], 1));
		//too far away for lava
		self::assertSame($all, $this->calculate(["#########", "o...S...#", "#########"], 2));
	}
}
