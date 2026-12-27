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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\DripstoneThickness;
use pocketmine\event\block\BlockGrowEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Dimension;
use pocketmine\world\World;

final class SpikeGrowthTest extends TestCase{

	/** @param array<int, Block> $blocks */
	private function createWorld(array &$blocks, Dimension $dimension = Dimension::OVERWORLD, int $light = 0, bool $loaded = true, bool $waterlogged = false, int $minY = 0) : World{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn($loaded);
		$world->method("getDimension")->willReturn($dimension);
		$world->method("getBlockLightAt")->willReturn($light);
		$world->method("isInWorld")->willReturnCallback(static fn(int $x, int $y, int $z) : bool => $y >= $minY && $y < 256);
		$world->method("getWaterloggingAt")->willReturn($waterlogged ? VanillaBlocks::WATER() : null);
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use (&$blocks, $world) : Block{
			$block = clone ($blocks[$y] ?? VanillaBlocks::AIR());
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("setBlock")->willReturnCallback(static function(Vector3 $position, Block $block) use (&$blocks) : void{
			$blocks[$position->getFloorY()] = $block;
		});
		return $world;
	}

	/** @return array<string, array{bool, int}> */
	public static function growthLengths() : array{
		return ["icicle" => [true, 5], "sulfur" => [false, 3]];
	}

	#[DataProvider("growthLengths")]
	public function testHangingTipGrowsToLimit(bool $icicle, int $maxLength) : void{
		$spike = ($icicle ? VanillaBlocks::ICICLE() : VanillaBlocks::SULFUR_SPIKE())->setHanging(true);
		$blocks = [20 => $icicle ? VanillaBlocks::PACKED_ICE() : VanillaBlocks::SULFUR()];
		for($length = 1; $length <= $maxLength; ++$length){
			$blocks[20 - $length] = (clone $spike)->setThickness(DripstoneThickness::TIP);
			if($length > 1){
				$blocks[21 - $length] = (clone $spike)->setThickness(DripstoneThickness::FRUSTUM);
			}
			$world = $this->createWorld($blocks);
			$tip = $world->getBlockAt(0, 20 - $length, 0);
			self::assertInstanceOf(PointedDripstone::class, $tip);
			self::assertTrue($tip->ticksRandomly());
			$tip->growColumn(true);
			if($length === $maxLength){
				self::assertArrayNotHasKey(19 - $length, $blocks);
			}else{
				self::assertSame($spike->getStateId(), $blocks[19 - $length]->getStateId());
			}
		}

		self::assertFalse((clone $spike)->setHanging(false)->ticksRandomly());
		self::assertFalse((clone $spike)->setThickness(DripstoneThickness::FRUSTUM)->ticksRandomly());
	}

	/** @return array<string, array{bool, Dimension, int, bool, bool, int, bool}> */
	public static function icicleObstacles() : array{
		return [
			"wrong support" => [false, Dimension::OVERWORLD, 0, true, false, 0, false],
			"nether" => [true, Dimension::NETHER, 0, true, false, 0, false],
			"light" => [true, Dimension::OVERWORLD, 5, true, false, 0, false],
			"unloaded chunk" => [true, Dimension::OVERWORLD, 0, false, false, 0, false],
			"waterlogged tip" => [true, Dimension::OVERWORLD, 0, true, true, 0, false],
			"world floor" => [true, Dimension::OVERWORLD, 0, true, false, 10, false],
			"magma" => [true, Dimension::OVERWORLD, 0, true, false, 0, true]
		];
	}

	#[DataProvider("icicleObstacles")]
	public function testIcicleGrowthRequiresValidEnvironment(bool $packedIce, Dimension $dimension, int $light, bool $loaded, bool $waterlogged, int $minY, bool $magma) : void{
		$blocks = [11 => $packedIce ? VanillaBlocks::PACKED_ICE() : VanillaBlocks::STONE(), 10 => VanillaBlocks::ICICLE()->setHanging(true)];
		if($magma){
			$blocks[7] = VanillaBlocks::MAGMA();
		}
		$tip = $this->createWorld($blocks, $dimension, $light, $loaded, $waterlogged, $minY)->getBlockAt(0, 10, 0);
		self::assertInstanceOf(Icicle::class, $tip);
		$tip->growColumn(true);
		self::assertArrayNotHasKey(9, $blocks);
	}

	public function testOnlySulfurGrowsStalagmites() : void{
		foreach([true, false] as $icicle){
			$spike = $icicle ? VanillaBlocks::ICICLE() : VanillaBlocks::SULFUR_SPIKE();
			$blocks = [
				12 => $icicle ? VanillaBlocks::PACKED_ICE() : VanillaBlocks::SULFUR(),
				11 => (clone $spike)->setHanging(true),
				1 => VanillaBlocks::STONE()
			];
			$world = $this->createWorld($blocks);
			$tip = $world->getBlockAt(0, 11, 0);
			self::assertTrue($tip instanceof Icicle || $tip instanceof SulfurSpike);
			$tip->growColumn(false);
			if($icicle){
				self::assertArrayNotHasKey(2, $blocks);
			}else{
				self::assertSame($spike->getStateId(), $blocks[2]->getStateId());
				$tip = $world->getBlockAt(0, 11, 0);
				self::assertInstanceOf(SulfurSpike::class, $tip);
				$tip->growColumn(false);
				self::assertSame($spike->getStateId(), $blocks[3]->getStateId());
			}
		}
	}

	public function testGrowthCanBeCancelled() : void{
		$blocks = [11 => VanillaBlocks::SULFUR(), 10 => VanillaBlocks::SULFUR_SPIKE()->setHanging(true)];
		$listener = new RegisteredListener(
			static function(BlockGrowEvent $event) : void{
				self::assertInstanceOf(SulfurSpike::class, $event->getNewState());
				$event->cancel();
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(BlockGrowEvent::class);
		$handlers->register($listener);
		try{
			$tip = $this->createWorld($blocks)->getBlockAt(0, 10, 0);
			self::assertInstanceOf(SulfurSpike::class, $tip);
			$tip->growColumn(true);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertArrayNotHasKey(9, $blocks);
	}
}
