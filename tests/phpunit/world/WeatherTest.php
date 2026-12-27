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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\LightningBolt;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\data\BedrockWorldData;
use Symfony\Component\Filesystem\Path;
use function array_filter;
use function array_values;
use function bin2hex;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class WeatherTest extends TestCase{

	public function testThunderCanEndWhileRainContinues() : void{
		$weather = new Weather(true, true, 4, 2);
		self::assertTrue($weather->isThundering());
		self::assertFalse($weather->tick());
		self::assertTrue($weather->tick());
		self::assertTrue($weather->isRaining());
		self::assertFalse($weather->isThundering());

		self::assertFalse($weather->tick());
		self::assertTrue($weather->tick());
		self::assertFalse($weather->isRaining());
		self::assertFalse($weather->isThundering());
	}

	public function testThunderTimerCanExpireBeforeItStartsRaining() : void{
		$weather = new Weather(false, false, 3, 1);
		self::assertFalse($weather->tick());
		self::assertFalse($weather->isThundering());
		self::assertFalse($weather->tick());
		self::assertTrue($weather->tick());
		self::assertTrue($weather->isRaining());
		self::assertTrue($weather->isThundering());
	}

	public function testBedrockWorldDataPersistsBothWeatherTimers() : void{
		$folder = Path::join(sys_get_temp_dir(), "pmmp-weather-" . bin2hex(random_bytes(8)));
		self::assertTrue(mkdir($folder));

		try{
			BedrockWorldData::generate($folder, "weather", WorldCreationOptions::create());
			$file = Path::join($folder, "level.dat");
			$data = new BedrockWorldData($file);
			$weather = new Weather(false, true, 2, 4);
			$weather->save($data);
			$data->save();

			$reopened = new BedrockWorldData($file);
			self::assertSame(0.0, $reopened->getRainLevel());
			self::assertSame(1.0, $reopened->getLightningLevel());
			self::assertSame(2, $reopened->getRainTime());
			self::assertSame(4, $reopened->getLightningTime());

			$reloaded = Weather::load($reopened);
			self::assertFalse($reloaded->isRaining());
			self::assertFalse($reloaded->isThundering());
			self::assertFalse($reloaded->tick());
			self::assertTrue($reloaded->tick());
			self::assertTrue($reloaded->isThundering());
			self::assertFalse($reloaded->tick());
			self::assertTrue($reloaded->tick());
			self::assertTrue($reloaded->isRaining());
			self::assertFalse($reloaded->isThundering());
		}finally{
			Filesystem::recursiveUnlink($folder);
		}
	}

	public function testRainRequiresAnExposedPositionInARainyBiome() : void{
		$chunk = new Chunk([], true);
		$chunk->setBiomeId(0, 8, 0, BiomeIds::PLAINS);
		$chunk->setBiomeId(1, 8, 0, BiomeIds::PLAINS);
		$chunk->setBiomeId(2, 8, 0, BiomeIds::DESERT);
		$chunk->setBiomeId(3, 8, 0, BiomeIds::ICE_PLAINS);
		$chunk->setBlockStateId(1, 12, 0, VanillaBlocks::STONE()->getStateId());

		$world = self::createWorld($chunk);
		(new \ReflectionProperty(World::class, "weather"))->setValue($world, new Weather(true, false, 10, 10));

		self::assertTrue($world->isRainingAt(new Vector3(0.5, 8.5, 0.5)));
		self::assertFalse($world->isRainingAt(new Vector3(1.5, 8.5, 0.5)), "Roof");
		self::assertFalse($world->isRainingAt(new Vector3(2.5, 8.5, 0.5)), "Dry biome");
		self::assertFalse($world->isRainingAt(new Vector3(3.5, 8.5, 0.5)), "Snowy biome");
		self::assertFalse($world->isRainingAt(new Vector3(16, 8, 0)), "Unloaded chunk");

		$world->setWeather(false, duration: 10);
		self::assertFalse($world->isRainingAt(new Vector3(0.5, 8.5, 0.5)));
	}

	public function testRainUsesTheBiomeAtTheActualHeight() : void{
		$chunk = new Chunk([], true);
		$chunk->setBiomeId(0, 8, 0, BiomeIds::PLAINS);
		$chunk->setBiomeId(0, 72, 0, BiomeIds::DESERT);
		$world = self::createWorld($chunk);
		(new \ReflectionProperty(World::class, "weather"))->setValue($world, new Weather(true, false, 10, 10));

		self::assertTrue($world->isRainingAt(new Vector3(0.5, 8.5, 0.5)));
		self::assertFalse($world->isRainingAt(new Vector3(0.5, 72.5, 0.5)));
	}

	public function testStrikeLightningDamagesAndIgnitesOnlyUncancelledNearbyTargets() : void{
		Timings::init();
		$world = self::createWorld(new Chunk([], true));
		$manager = self::createStub(WorldManager::class);
		$manager->method("findEntity")->willReturnCallback($world->getEntity(...));
		$server = self::createStub(Server::class);
		$server->method("getWorldManager")->willReturn($manager);
		(new \ReflectionProperty(World::class, "server"))->setValue($world, $server);

		$target = new Zombie(new Location(9, 64, 8, $world, 0, 0));
		$protected = new Zombie(new Location(8, 64, 10, $world, 0, 0));
		$source = new Zombie(new Location(13, 64, 8, $world, 0, 0));
		$hitTargets = 0;
		$handler = static function(EntityDamageByEntityEvent $event) use ($protected, $source, &$hitTargets) : void{
			++$hitTargets;
			self::assertSame(EntityDamageEvent::CAUSE_LIGHTNING, $event->getCause());
			self::assertSame($source, $event->getDamager());
			if($event->getEntity() === $protected){
				$event->cancel();
			}
		};
		$list = HandlerListManager::global()->getListFor(EntityDamageByEntityEvent::class);
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("lightning test"));
		$list->register($listener);
		try{
			$world->strikeLightning(new Vector3(8, 64, 8), $source);
			self::assertSame(2, $hitTargets);
			self::assertSame(15.0, $target->getHealth());
			self::assertSame(160, $target->getFireTicks());
			self::assertSame(20.0, $protected->getHealth());
			self::assertFalse($protected->isOnFire());
			self::assertSame(20.0, $source->getHealth());
			self::assertFalse($source->isOnFire());

			$bolts = array_values(array_filter($world->getEntities(), fn(Entity $entity) => $entity instanceof LightningBolt));
			self::assertCount(1, $bolts);
			$bolt = $bolts[0];
			$bolt->onUpdate(1);
			self::assertFalse($bolt->isFlaggedForDespawn());
			$bolt->onUpdate(2);
			self::assertTrue($bolt->isFlaggedForDespawn());
			self::assertFalse($bolt->canSaveWithChunk());
		}finally{
			$list->unregister($listener);
			foreach($world->getEntities() as $entity){
				$entity->close();
			}
		}
	}

	private static function createWorld(Chunk $chunk) : World{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		foreach([
			"chunks" => [World::chunkHash(0, 0) => $chunk],
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"minY" => World::Y_MIN,
			"maxY" => World::Y_MAX
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
		}
		return $world;
	}
}
