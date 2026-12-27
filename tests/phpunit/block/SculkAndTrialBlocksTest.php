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
use pocketmine\block\tile\PreservedDataTile;
use pocketmine\block\tile\Vault as TileVault;
use pocketmine\block\utils\SculkSensorPhase;
use pocketmine\block\utils\TrialSpawnerState;
use pocketmine\block\utils\VaultState;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\VersionInfo;
use pocketmine\world\World;

class SculkAndTrialBlocksTest extends TestCase{

	public function testStatesAreDistinct() : void{
		$sensor = VanillaBlocks::CALIBRATED_SCULK_SENSOR();
		$ids = [];
		foreach(Facing::HORIZONTAL as $facing){
			foreach(SculkSensorPhase::cases() as $phase){
				$ids[$sensor->setFacing($facing)->setPhase($phase)->getStateId()] = true;
			}
		}
		self::assertCount(12, $ids);

		$vault = VanillaBlocks::VAULT();
		$ids = [];
		foreach(Facing::HORIZONTAL as $facing){
			foreach(VaultState::cases() as $state){
				foreach([false, true] as $ominous){
					$ids[$vault->setFacing($facing)->setState($state)->setOminous($ominous)->getStateId()] = true;
				}
			}
		}
		self::assertCount(32, $ids);
	}

	public function testTrialSpawnerLight() : void{
		$spawner = VanillaBlocks::TRIAL_SPAWNER();
		self::assertSame(0, $spawner->getLightLevel());
		self::assertSame(4, $spawner->setState(TrialSpawnerState::ACTIVE)->getLightLevel());
		self::assertSame(8, $spawner->setOminous(true)->getLightLevel());
	}

	public function testNoLootWithoutSilkTouch() : void{
		$item = VanillaItems::AIR();
		foreach([VanillaBlocks::SCULK_VEIN(), VanillaBlocks::SCULK_CATALYST(), VanillaBlocks::SCULK_SENSOR(), VanillaBlocks::SCULK_SHRIEKER(), VanillaBlocks::TRIAL_SPAWNER(), VanillaBlocks::VAULT()] as $block){
			self::assertSame([], $block->getDrops($item), $block->getName());
		}
	}

	public function testTilePreservesData() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$tile = new TileVault($world, new Vector3(0, 0, 0));
		$tile->readSaveData(CompoundTag::create()
			->setString("id", "Vault")
			->setLong(VersionInfo::TAG_WORLD_DATA_VERSION, 1)
			->setTag("config", CompoundTag::create()->setString("loot_table", "test")));

		$write = new \ReflectionMethod(PreservedDataTile::class, "writeSaveData");
		$write->invoke($tile, $out = new CompoundTag());

		self::assertSame(1, $out->getCount());
		self::assertSame("test", $out->getCompoundTag("config")?->getString("loot_table"));
		self::assertNull($tile->getCleanedNBT());
	}
}
