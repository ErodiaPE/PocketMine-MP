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
use pocketmine\block\tile\SculkSensor as TileSculkSensor;
use pocketmine\block\tile\Tile;
use pocketmine\block\tile\TrialSpawner as TileTrialSpawner;
use pocketmine\block\tile\Vault as TileVault;
use pocketmine\block\utils\SculkSensorPhase;
use pocketmine\block\utils\TrialSpawnerRun;
use pocketmine\block\utils\TrialSpawnerState;
use pocketmine\block\utils\VaultState;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\Zombie;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\PlayerStubTrait;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\Position;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;

final class SculkAndTrialGameplayTest extends TestCase{
	use PlayerStubTrait;

	private int $tick = 100;
	private World $world;
	private Position $position;
	private Block $block;
	private Tile $tile;
	private bool $woolBarrier = false;
	/** @var list<Item> */
	private array $drops = [];

	protected function setUp() : void{
		Timings::init();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->tick);
		$world = self::createStub(World::class);
		$this->world = $world;
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$this->position = new Position(0, 0, 0, $this->world);
		$world->method("getBlock")->willReturnCallback(function(Vector3 $position) : Block{
			if($position->floor()->equals($this->position)){
				return $this->block;
			}
			return $this->woolBarrier && $position->getFloorX() === 1 ? VanillaBlocks::WOOL() : VanillaBlocks::AIR();
		});
		$world->method("getTile")->willReturnCallback(fn(Vector3 $position) : ?Tile =>
			$position->floor()->equals($this->position) ? $this->tile : null
		);
		$world->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			$this->setBlock($block);
		});
		$world->method("dropItem")->willReturnCallback(function(Vector3 $position, Item $item) : ?ItemEntity{
			$this->drops[] = $item;
			return null;
		});
	}

	private function setBlock(Block $block) : void{
		$this->block = clone $block;
		$this->block->position($this->world, 0, 0, 0);
	}

	public function testSculkSensorHonoursTheArrivalAndCooldownTicks() : void{
		$this->setBlock(VanillaBlocks::SCULK_SENSOR());
		$tile = new TileSculkSensor($this->world, $this->position);
		$this->tile = $tile;
		$source = new Vector3(3.5, 0.5, 0.5);
		self::assertInstanceOf(SculkSensor::class, $this->block);

		$this->woolBarrier = true;
		self::assertFalse($this->block->receiveVibration($source, 13));
		$this->woolBarrier = false;
		self::assertTrue($this->block->receiveVibration($source, 13));
		self::assertFalse($this->block->receiveVibration($source, 12));

		$this->tick = 102;
		$this->block->onScheduledUpdate();
		self::assertSame(SculkSensorPhase::INACTIVE, $this->block->getPhase());

		$this->tick = 103;
		$this->block->onScheduledUpdate();
		self::assertSame(SculkSensorPhase::ACTIVE, $this->block->getPhase());
		self::assertSame(13, $this->block->getLastVibrationFrequency());
		self::assertSame(10, $this->block->getOutputSignalStrength());

		//A reload restores the active phase without an in-flight wave or a runtime deadline.
		$saved = $tile->saveNBT();
		$tile->close();
		$tile = new TileSculkSensor($this->world, $this->position);
		$this->tile = $tile;
		$tile->readSaveData($saved);
		self::assertNull($tile->getPendingVibration());
		$this->block->resumeUpdates();
		$this->tick = 133;
		$this->block->onScheduledUpdate();
		self::assertSame(SculkSensorPhase::COOLDOWN, $this->block->getPhase());
		self::assertSame(0, $this->block->getOutputSignalStrength());

		$this->tick = 143;
		$this->block->onScheduledUpdate();
		$this->block->onNearbyBlockChange();
		self::assertSame(SculkSensorPhase::INACTIVE, $this->block->getPhase());
		self::assertSame(0, $tile->getPhaseEnd());
		$tile->close();
	}

	public function testVaultReleasesRewardsOnceAfterReload() : void{
		$this->setBlock(VanillaBlocks::VAULT());
		$tile = new TileVault($this->world, $this->position);
		$this->tile = $tile;
		$player = self::createPlayerStub();
		$player->method("isAlive")->willReturn(true);
		$player->method("hasFiniteResources")->willReturn(true);
		$player->method("getUniqueId")->willReturn(Uuid::uuid4());
		$player->method("getPosition")->willReturn(new Position(0.5, 0, 2, $this->world));
		$player->method("getEyePos")->willReturn(new Vector3(0.5, 1.6, 2));
		$key = VanillaItems::TRIAL_KEY()->setCount(2);
		$click = new Vector3(0.5, 0.5, 1);

		self::assertTrue($this->block->onInteract($key, Facing::SOUTH, $click, $player));
		self::assertSame(2, $key->getCount());
		$tile->setRewards([VanillaItems::APPLE(), VanillaItems::DIAMOND()]);
		self::assertTrue($this->block->onInteract($key, Facing::SOUTH, $click, $player));
		self::assertSame(1, $key->getCount());
		self::assertInstanceOf(Vault::class, $this->block);
		self::assertSame(VaultState::UNLOCKING, $this->block->getState());

		$saved = $tile->saveNBT();
		$tile->close();
		$tile = new TileVault($this->world, $this->position);
		$this->tile = $tile;
		$tile->readSaveData($saved);
		$this->block->resumeUpdates();
		$this->tick = 114;
		$this->block->onScheduledUpdate();
		self::assertSame(VaultState::EJECTING, $this->block->getState());
		$this->tick = 119;
		$this->block->onScheduledUpdate();
		$this->block->onScheduledUpdate();
		self::assertCount(1, $this->drops);

		$this->tick = 124;
		$this->block->onScheduledUpdate();
		$this->tick = 129;
		$this->block->onScheduledUpdate();
		self::assertSame(VaultState::INACTIVE, $this->block->getState());
		self::assertSame([], $tile->getPendingRewards());
		self::assertCount(2, $this->drops);
		self::assertTrue($this->block->onInteract($key, Facing::SOUTH, $click, $player));
		self::assertSame(1, $key->getCount());

		$tile->close();
	}

	public function testTrialCompletionAndCooldownPersistWithoutLiveMobs() : void{
		$this->setBlock(VanillaBlocks::TRIAL_SPAWNER()->setState(TrialSpawnerState::ACTIVE));
		$tile = new TileTrialSpawner($this->world, $this->position);
		$this->tile = $tile;
		$tile->setEntityTypeId(Zombie::getNetworkTypeId());
		$tile->setRewards([VanillaItems::TRIAL_KEY()]);
		$participant = Uuid::uuid4()->toString();
		$tile->setRunData(new TrialSpawnerRun([$participant], 6));
		$mob = $this->createMock(Living::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($mob, true);
		$mob->method("isAlive")->willReturn(true);
		$mob->expects(self::once())->method("setCanSaveWithChunk")->with(false);
		$mob->expects(self::once())->method("flagForDespawn");
		$tile->addActiveMob($mob);

		$data = $tile->saveNBT();
		$tile->close();
		$tile = new TileTrialSpawner($this->world, $this->position);
		$this->tile = $tile;
		$tile->readSaveData($data);
		self::assertSame([], $tile->getActiveMobs());
		self::assertSame(6, $tile->getRunData()?->defeated);
		self::assertInstanceOf(TrialSpawner::class, $this->block);
		$this->block->resumeUpdates();
		$this->tick = 120;
		$this->block->onScheduledUpdate();
		self::assertSame(TrialSpawnerState::WAITING_FOR_REWARD_EJECTION, $this->block->getState());
		$this->tick = 150;
		$this->block->onScheduledUpdate();
		self::assertSame(TrialSpawnerState::EJECTING_REWARD, $this->block->getState());
		$this->tick = 180;
		$this->block->onScheduledUpdate();
		self::assertCount(1, $this->drops);
		$this->tick = 210;
		$this->block->onScheduledUpdate();
		self::assertSame(TrialSpawnerState::COOLDOWN, $this->block->getState());
		self::assertSame(1, $tile->getRunData()?->rewardIndex);
		self::assertGreaterThan(0, $tile->getRunData()?->cooldownUntil);
		self::assertNull(TrialSpawnerRun::fromNbt(CompoundTag::create()->setInt("Defeated", -1)));

		$tile->close();
	}
}
