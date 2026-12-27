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

namespace pocketmine\entity;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\IntMetadataProperty;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;
use function count;
use function mt_srand;

final class EffectMobsTest extends TestCase{
	private World&MockObject $world;
	private Location $location;
	/** @var list<Entity> */
	private array $added = [];

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createMock(World::class);
		$this->world->method("getServer")->willReturn(self::createStub(Server::class));
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("addEntity")->willReturnCallback(function(Entity $entity) : void{
			$this->added[] = $entity;
		});
		$this->location = new Location(0.5, 65, 0.5, $this->world, 0, 0);
	}

	protected function tearDown() : void{
		foreach($this->added as $entity){
			$entity->close();
		}
	}

	public function testOozingSpawnsTwoMediumSlimesAndRetainsSizeAndHealthOnReload() : void{
		$this->world->expects(self::exactly(2))->method("getViewersForPosition");
		$source = new Zombie($this->location);
		VanillaEffects::OOZING()->onDeath($source, $source->getPosition());
		self::assertCount(3, $this->added);
		foreach([1, 2] as $index){
			$slime = $this->added[$index];
			self::assertInstanceOf(Slime::class, $slime);
			self::assertSame(EntityIds::SLIME, $slime::getNetworkTypeId());
			self::assertSame(1.04, $slime->getSize()->getHeight());
			self::assertSame(1.04, $slime->getSize()->getWidth());
			self::assertSame(4, $slime->getMaxHealth());
			self::assertSame(4.0, $slime->getHealth());
			$metadata = new EntityMetadataCollection();
			(new \ReflectionMethod(Slime::class, "syncNetworkData"))->invoke($slime, $metadata);
			self::assertEquals(new IntMetadataProperty(2), $metadata->getAll()[EntityMetadataProperties::VARIANT]);

			$slime->setHealth(2);
			$save = $slime->saveNBT();
			self::assertSame(1, $save->getByte("Size"));
			$loaded = EntityFactory::getInstance()->createFromData($this->world, $save);
			self::assertInstanceOf(Slime::class, $loaded);
			self::assertSame(1.04, $loaded->getSize()->getHeight());
			self::assertSame(4, $loaded->getMaxHealth());
			self::assertSame(2.0, $loaded->getHealth());
		}
	}

	public function testSlimeHandlesBedrockSizeAndFallsBackForInvalidData() : void{
		$large = new Slime($this->location, CompoundTag::create()->setByte("Size", 3));
		self::assertSame(2.08, $large->getSize()->getWidth());
		self::assertSame(16.0, $large->getHealth());

		foreach([CompoundTag::create()->setInt("Size", 500), CompoundTag::create()->setString("Size", "large")] as $nbt){
			$small = new Slime($this->location, $nbt->setFloat("Health", 12));
			self::assertSame(0.52, $small->getSize()->getHeight());
			self::assertSame(1.0, $small->getHealth());
			self::assertSame(0, $small->saveNBT()->getByte("Size"));
		}
	}

	public function testInfestedSpawnsHealthySilverfishThatCanBeSaved() : void{
		$this->world->expects(self::exactly(2))->method("getViewersForPosition");
		$source = new Zombie($this->location);
		mt_srand(6); // Trigger roll, then two silverfish.
		try{
			VanillaEffects::INFESTED()->onHurt($source);
		}finally{
			mt_srand();
		}
		$count = count($this->added);
		self::assertSame(3, $count);
		for($index = 1; $index < $count; ++$index){
			$silverfish = $this->added[$index];
			self::assertInstanceOf(Silverfish::class, $silverfish);
			self::assertSame(EntityIds::SILVERFISH, $silverfish::getNetworkTypeId());
			self::assertSame(0.3, $silverfish->getSize()->getHeight());
			self::assertSame(0.4, $silverfish->getSize()->getWidth());
			self::assertSame(8.0, $silverfish->getHealth());
			self::assertSame(0.2, $silverfish->getMotion()->y);
			$silverfish->setHealth(5);
			$loaded = EntityFactory::getInstance()->createFromData($this->world, $silverfish->saveNBT());
			self::assertInstanceOf(Silverfish::class, $loaded);
			self::assertSame(8, $loaded->getMaxHealth());
			self::assertSame(5.0, $loaded->getHealth());
		}
	}
}
