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
use pocketmine\block\tile\Conduit as TileConduit;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\PlayerStubTrait;
use pocketmine\timings\Timings;
use pocketmine\world\Position;
use pocketmine\world\World;
use function array_keys;

final class ConduitTest extends TestCase{
	use PlayerStubTrait;

	/** @var array<string, Block> */
	private array $frame = [];
	private bool $waterFilled = true;

	public function testFrameTiersAndWaterBothControlTheEffect() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$tile = new TileConduit($world, new Position(0, 10, 0, $world));
		$world->method("getTile")->willReturn($tile);

		$ring = [];
		//Construct the three square rings edge by edge, allowing the intersection blocks to coincide.
		for($offset = -2; $offset <= 2; ++$offset){
			foreach([-2, 2] as $edge){
				foreach([
					"$offset:" . (10 + $edge) . ":0", "$edge:" . (10 + $offset) . ":0",
					"$offset:10:$edge", "$edge:10:$offset",
					"0:" . (10 + $edge) . ":$offset", "0:" . (10 + $offset) . ":$edge"
				] as $key){
					$ring[$key] = true;
				}
			}
		}
		self::assertCount(42, $ring);
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) : Block{
			return $this->frame["$x:$y:$z"] ?? (($x >= -1 && $x <= 1 && $y >= 9 && $y <= 11 && $z >= -1 && $z <= 1 &&
				($this->waterFilled || $y !== 11)) ? VanillaBlocks::WATER() : VanillaBlocks::AIR());
		});
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());

		$near = self::createPlayerStub();
		$near->method("getPosition")->willReturn(new Position(30.5, 10.5, 0.5, $world));
		$near->method("isAlive")->willReturn(true);
		$near->method("isUnderwater")->willReturn(true);
		$nearEffects = $this->createMock(EffectManager::class);
		$nearEffects->expects(self::exactly(3))->method("add")->with(self::callback(static function(EffectInstance $instance) : bool{
			return $instance->getType() === VanillaEffects::CONDUIT_POWER() && $instance->getDuration() === 260 && $instance->isAmbient();
		}));
		$near->method("getEffects")->willReturn($nearEffects);

		$far = self::createPlayerStub();
		$far->method("getPosition")->willReturn(new Position(40.5, 10.5, 0.5, $world));
		$far->method("isAlive")->willReturn(true);
		$far->method("isUnderwater")->willReturn(true);
		$farEffects = $this->createMock(EffectManager::class);
		$farEffects->expects(self::exactly(2))->method("add");
		$far->method("getEffects")->willReturn($farEffects);

		$dry = self::createPlayerStub();
		$dry->method("getPosition")->willReturn(new Position(15.5, 10.5, 0.5, $world));
		$dry->method("isAlive")->willReturn(true);
		$dryEffects = $this->createMock(EffectManager::class);
		$dryEffects->expects(self::never())->method("add");
		$dry->method("getEffects")->willReturn($dryEffects);
		$world->method("getPlayers")->willReturn([1 => $near, 2 => $far, 3 => $dry]);

		$conduit = VanillaBlocks::CONDUIT();
		$conduit->position($world, 0, 10, 0);
		$this->frame["0:10:0"] = $conduit;
		$fence = VanillaBlocks::OAK_FENCE();
		$fence->position($world, 1, 10, 0);
		$this->frame["1:10:0"] = $fence;
		$world->method("getWaterloggingAt")->willReturnCallback(static fn(int $x, int $y, int $z) : ?Water =>
			$x === 1 && $y === 10 && $z === 0 ? VanillaBlocks::WATER() : null
		);
		$this->frame["2:12:2"] = VanillaBlocks::PRISMARINE();
		foreach(array_keys($ring) as $index => $key){
			$this->frame[$key] = VanillaBlocks::SEA_LANTERN();
			switch($index + 1){
				case 15:
					$conduit->onScheduledUpdate();
					self::assertFalse($tile->isActive());
					break;
				case 16:
				case 21:
				case 42:
					$conduit->onScheduledUpdate();
					self::assertTrue($tile->isActive());
					self::assertSame(1, $tile->getSpawnCompound()->getByte("Active"));
					break;
			}
		}

		$this->waterFilled = false;
		$conduit->onScheduledUpdate();
		self::assertFalse($tile->isActive());
		self::assertSame(0, $tile->getSpawnCompound()->getByte("Active"));
		$tile->close();
	}

	public function testNoPlayersSkipsTheFrameAndSchedulesTheNextUpdate() : void{
		Timings::init();
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$tile = new TileConduit($world, new Position(0, 10, 0, $world));
		$world->method("getTile")->willReturn($tile);
		$world->method("getPlayers")->willReturn([]);
		$world->expects(self::never())->method("getBlockAt");
		$world->expects(self::once())->method("scheduleDelayedBlockUpdate")->with($tile->getPosition(), 40);

		$conduit = VanillaBlocks::CONDUIT();
		$conduit->position($world, 0, 10, 0);
		$conduit->onScheduledUpdate();
		self::assertFalse($tile->isActive());
		$tile->close();
	}
}
