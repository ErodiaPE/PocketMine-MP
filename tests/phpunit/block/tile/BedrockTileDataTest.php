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

namespace pocketmine\block\tile;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\TrialSpawnerRun;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class BedrockTileDataTest extends TestCase{
	private function createLoadedWorld() : World{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		return $world;
	}

	public function testCommandDataStaysInWorldSave() : void{
		$world = $this->createLoadedWorld();
		$tile = new CommandBlock($world, new Vector3(1, 2, 3));
		$future = CompoundTag::create()->setString("data", "original");
		$tile->readSaveData(CompoundTag::create()
			->setInt("x", 99)
			->setString("Command", "say saved")
			->setString("TickDelay", "malformed")
			->setTag("future", $future));
		$future->setString("data", "changed");
		$tile->copyDataFromItem(VanillaItems::STICK()->setCustomBlockData(CompoundTag::create()->setString("Command", "say forged")));

		self::assertSame("say saved", $tile->getCommand());
		self::assertSame(0, $tile->getTickDelay());
		self::assertNull($tile->getCleanedNBT());
		$saved = $tile->saveNBT();
		self::assertSame(1, $saved->getInt("x"));
		self::assertSame("malformed", $saved->getString("TickDelay"));
		self::assertSame("original", $saved->getCompoundTag("future")?->getString("data"));
		self::assertNull($tile->getSpawnCompound()->getTag("Command"));
		self::assertNull($tile->getSpawnCompound()->getTag("future"));

		$tile->setCommand("say updated");
		$tile->setTickDelay(20);
		self::assertSame("say updated", $tile->saveNBT()->getString("Command"));
		self::assertSame(20, $tile->saveNBT()->getInt("TickDelay"));
	}

	public function testTypedGatewayKeepsUnknownFieldsAndHidesDestination() : void{
		$tile = new EndGateway($this->createLoadedWorld(), Vector3::zero());
		$tile->readSaveData(CompoundTag::create()
			->setInt("Age", 10)
			->setTag("ExitPortal", new ListTag([new IntTag(4), new IntTag(63), new IntTag(-2)]))
			->setString("FutureProperty", "future"));
		self::assertEquals(new Vector3(4, 63, -2), $tile->getExitPortal());
		self::assertNull($tile->getSpawnCompound()->getTag("ExitPortal"));

		$before = $tile->getSerializedSpawnCompound();
		$tile->setExitPortal(new Vector3(8, 61, 5));
		$tile->setAge(200);
		self::assertNotSame($before, $tile->getSerializedSpawnCompound());
		self::assertSame(200, $tile->getSpawnCompound()->getInt("Age"));
		self::assertSame("future", $tile->saveNBT()->getString("FutureProperty"));

		$tile->readSaveData(CompoundTag::create()->setString("ExitPortal", "malformed"));
		self::assertNull($tile->getExitPortal());
		self::assertSame("malformed", $tile->saveNBT()->getString("ExitPortal"));
	}

	public function testVaultPreservesClaimsAndUnknownRewards() : void{
		$world = $this->createLoadedWorld();
		$tile = new Vault($world, Vector3::zero());
		$tile->readSaveData(CompoundTag::create()
			->setTag("config", CompoundTag::create()
				->setFloat("activation_range", 5.0)
				->setString("loot_table", "server-private"))
			->setTag("data", CompoundTag::create()
				->setTag("rewarded_players", new ListTag([new LongTag(12345)]))
				->setTag("items_to_eject", new ListTag([new LongTag(999)]))));
		self::assertTrue($tile->hasPendingRewardData());
		self::assertSame([], $tile->getPendingRewards());
		self::assertSame(5.0, $tile->getActivationRange());
		self::assertNull($tile->getSpawnCompound()->getTag("config"));
		self::assertNull($tile->getSpawnCompound()->getTag("data"));

		$key = VanillaItems::TRIAL_KEY();
		$uuid = "11111111-2222-4333-8444-555555555555";
		$tile->setKey($key);
		$tile->rewardPlayer($uuid);
		$tile->rewardPlayer($uuid);
		$tile->setDisplayItem(VanillaItems::APPLE()->setCustomName("Private display tag"));

		$saved = $tile->saveNBT();
		self::assertSame("server-private", $saved->getCompoundTag("config")?->getString("loot_table"));
		self::assertSame([12345], $saved->getCompoundTag("data")?->getListTag("rewarded_players")?->getAllValues());
		self::assertSame([999], $saved->getCompoundTag("data")?->getListTag("items_to_eject")?->getAllValues());
		self::assertSame([$uuid], $saved->getListTag("PMMP_RewardedPlayers")?->getAllValues());
		$visible = $tile->getSpawnCompound()->getCompoundTag("display_item");
		self::assertSame("minecraft:apple", $visible?->getString("Name"));
		self::assertNull($visible->getTag("tag"));

		$loaded = new Vault($world, Vector3::zero());
		$loaded->readSaveData($saved);
		self::assertTrue($loaded->hasRewardedPlayer($uuid));
		self::assertTrue($loaded->getKey()?->equalsExact($key));
		$loaded->setPendingRewards([VanillaItems::APPLE()->setCount(3)]);
		self::assertSame(3, $loaded->getPendingRewards()[0]->getCount());
		$loaded->setPendingRewards([]);
		self::assertFalse($loaded->hasPendingRewardData());
	}

	public function testTrialSpawnerInterpretsOnlyKnownConfigFields() : void{
		$tile = new TrialSpawner($this->createLoadedWorld(), Vector3::zero());
		$tile->readSaveData(CompoundTag::create()
			->setTag("normal_config", CompoundTag::create()
				->setFloat("total_mobs", 3.5)
				->setFloat("total_mobs_added_per_player", 1.5)
				->setInt("spawn_range", 8))
			->setTag("ominous_config", CompoundTag::create()->setFloat("simultaneous_mobs", 3.0))
			->setTag("spawn_data", CompoundTag::create()
				->setString("TypeID", "minecraft:zombie")
				->setString("equipment_loot_table", "server-private")));

		self::assertSame("minecraft:zombie", $tile->getEntityTypeId());
		self::assertSame(5, $tile->getEntityLimit(true, 2));
		self::assertSame(4, $tile->getSimultaneousEntityLimit(true, 2));
		self::assertSame(8, $tile->getSpawnRange(true));

		$tile->setEntityTypeId("minecraft:squid");
		self::assertSame("server-private", $tile->saveNBT()->getCompoundTag("spawn_data")?->getString("equipment_loot_table"));
		$visible = $tile->getSpawnCompound()->getCompoundTag("spawn_data");
		self::assertSame("minecraft:squid", $visible?->getString("TypeId"));
		self::assertNull($visible->getTag("equipment_loot_table"));

		$run = new TrialSpawnerRun(["11111111-2222-4333-8444-555555555555"], 2, 1, 50);
		$tile->setRunData($run);
		self::assertNull($tile->getSpawnCompound()->getTag("PMMP_TrialRun"));
		$loaded = new TrialSpawner($this->createLoadedWorld(), Vector3::zero());
		$loaded->readSaveData($tile->saveNBT());
		self::assertEquals($run, $loaded->getRunData());
	}

	public function testSculkDataKeepsBedrockVibrationListener() : void{
		$world = $this->createLoadedWorld();
		$tile = new CalibratedSculkSensor($world, Vector3::zero());
		$tile->readSaveData(CompoundTag::create()->setTag("VibrationListener", CompoundTag::create()
			->setLong("source", 1)));
		$tile->setSignalStrength(10);
		$tile->setLastVibrationFrequency(7);
		self::assertNull($tile->getSpawnCompound()->getTag("VibrationListener"));
		self::assertSame(1, $tile->saveNBT()->getCompoundTag("VibrationListener")?->getLong("source"));

		$loaded = new CalibratedSculkSensor($world, Vector3::zero());
		$loaded->readSaveData($tile->saveNBT());
		self::assertSame(10, $loaded->getSignalStrength());
		self::assertSame(7, $loaded->getLastVibrationFrequency());
		$this->expectException(\InvalidArgumentException::class);
		$loaded->setSignalStrength(16);
	}

	public function testMovingBlockDoesNotExposeAttachedTileNbt() : void{
		$tile = new MovingBlock($this->createLoadedWorld(), Vector3::zero());
		$tile->readSaveData(CompoundTag::create()
			->setInt("pistonPosX", 5)
			->setString("FutureServerProperty", "retained")
			->setTag("movingEntity", CompoundTag::create()->setString("Command", "world only")));

		self::assertSame("world only", $tile->saveNBT()->getCompoundTag("movingEntity")?->getString("Command"));
		self::assertSame(5, $tile->getSpawnCompound()->getInt("pistonPosX"));
		self::assertNull($tile->getSpawnCompound()->getTag("movingEntity"));
		self::assertSame("retained", $tile->saveNBT()->getString("FutureServerProperty"));
		self::assertNull($tile->getSpawnCompound()->getTag("FutureServerProperty"));
		self::assertNull($tile->getCleanedNBT());

		$tile->readSaveData(CompoundTag::create()->setInt("pistonPosX", 6));
		self::assertSame(6, $tile->getSpawnCompound()->getInt("pistonPosX"));
		self::assertNull($tile->saveNBT()->getTag("FutureServerProperty"));
		self::assertNull($tile->saveNBT()->getTag("movingEntity"));
	}
}
