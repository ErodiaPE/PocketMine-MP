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
use pocketmine\block\Fire;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\command\CommandSender;
use pocketmine\command\defaults\GameRuleCommand;
use pocketmine\command\defaults\WeatherCommand;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\lang\KnownTranslationFactory;
use pocketmine\lang\Translatable;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionManager;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WritableWorldProvider;
use function strtoupper;

final class GameRulesTest extends TestCase{
	/** @var list<Permission> */
	private array $registeredPermissions = [];

	protected function setUp() : void{
		foreach([DefaultPermissionNames::COMMAND_GAMERULE, DefaultPermissionNames::COMMAND_WEATHER_QUERY, DefaultPermissionNames::COMMAND_WEATHER_SET] as $name){
			$permission = new Permission($name);
			if(PermissionManager::getInstance()->addPermission($permission)){
				$this->registeredPermissions[] = $permission;
			}
		}
	}

	protected function tearDown() : void{
		foreach($this->registeredPermissions as $permission){
			PermissionManager::getInstance()->removePermission($permission);
		}
	}

	private static function createWorld(int $biome = BiomeIds::PLAINS) : World{
		$chunk = new Chunk([], true);
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				for($y = 64; $y < 80; ++$y){
					$chunk->setBiomeId($x, $y, $z, $biome);
				}
			}
		}
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		foreach([
			"chunks" => [World::chunkHash(0, 0) => $chunk],
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"folderName" => "test",
			"displayName" => "test",
			"minY" => World::Y_MIN,
			"maxY" => World::Y_MAX,
			"weather" => new Weather(false, false, 0, 0),
			"scheduledBlockUpdateQueue" => new \pocketmine\utils\ReversePriorityQueue(),
			"neighbourBlockUpdateQueue" => new \SplQueue()
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
		}
		(new \ReflectionProperty(World::class, "server"))->setValue($world, self::createStub(Server::class));
		$provider = self::createStub(WritableWorldProvider::class);
		$provider->method("getWorldData")->willReturn(self::createStub(WorldData::class));
		(new \ReflectionProperty(World::class, "provider"))->setValue($world, $provider);
		Timings::init();
		$world->timings = new WorldTimings($world);
		return $world;
	}

	public function testNamesAndValues() : void{
		foreach(GameRule::cases() as $rule){
			self::assertSame($rule, GameRule::fromName(strtoupper($rule->value)));
			self::assertTrue($rule->isValid($rule->getDefault()));
		}
		self::assertNull(GameRule::fromName("nope"));
		self::assertFalse(GameRule::PVP->parse("FALSE"));
		self::assertNull(GameRule::PVP->parse("0"));
		self::assertSame(0, GameRule::RANDOM_TICK_SPEED->parse("0"));
		foreach(["true", "-1", "4097", "1.5", "99999999999999999999", ""] as $text){
			self::assertNull(GameRule::RANDOM_TICK_SPEED->parse($text));
		}
	}

	public function testOnlyExplicitValuesAreSaved() : void{
		$data = CompoundTag::create();
		(new GameRules(7))->save($data);
		self::assertCount(0, $data);

		$rules = new GameRules(7);
		$rules->set(GameRule::KEEP_INVENTORY, true);
		$rules->set(GameRule::PLAYERS_SLEEPING_PERCENTAGE, 50);
		$rules->save($data);
		$loaded = new GameRules(9);
		$loaded->load($data);
		self::assertTrue($loaded->get(GameRule::KEEP_INVENTORY));
		self::assertSame(50, $loaded->get(GameRule::PLAYERS_SLEEPING_PERCENTAGE));
		self::assertSame(9, $loaded->get(GameRule::RANDOM_TICK_SPEED), "The configured value applies until the rule is set");
	}

	public function testClientNeverRegeneratesByItself() : void{
		$rules = new GameRules();
		$rules->set(GameRule::SHOW_COORDINATES, true);
		$network = $rules->toNetwork();
		self::assertFalse($network["naturalregeneration"]->getValue());
		self::assertFalse($network["locatorbar"]->getValue());
		self::assertTrue($network["showcoordinates"]->getValue());
	}

	private static function burn(World $world, Vector3 $pos, int $ticks) : bool{
		for($i = 0; $i < $ticks; ++$i){
			$fire = $world->getBlock($pos);
			if(!$fire instanceof Fire){
				return false;
			}
			$fire->onRandomTick();
		}
		return $world->getBlock($pos) instanceof Fire;
	}

	public function testRainExtinguishesFireOnlyWhereItFalls() : void{
		$pos = new Vector3(8, 65, 8);
		foreach([
			//ground, biome, rain, survives
			"rain" => [VanillaBlocks::STONE(), BiomeIds::PLAINS, true, false],
			"eternal" => [VanillaBlocks::NETHERRACK(), BiomeIds::PLAINS, true, true],
			"desert" => [VanillaBlocks::NETHERRACK(), BiomeIds::DESERT, true, true]
		] as $name => [$ground, $biome, $rain, $survives]){
			$world = self::createWorld($biome);
			$world->setBlock($pos->down(), $ground, false);
			$world->setBlock($pos, VanillaBlocks::FIRE(), false);
			$world->setWeather($rain, duration: 1000);
			self::assertSame($survives, self::burn($world, $pos, 100), $name);
		}
	}

	public function testRainStopsFireFromSpreading() : void{
		foreach([[true, false], [false, false], [true, true]] as [$rain, $roof]){
			$world = self::createWorld();
			if($roof){
				for($x = 0; $x < 16; ++$x){
					for($z = 0; $z < 16; ++$z){
						$world->setBlock(new Vector3($x, 79, $z), VanillaBlocks::STONE(), false);
					}
				}
			}
			for($x = 5; $x <= 11; ++$x){
				for($z = 5; $z <= 11; ++$z){
					$world->setBlock(new Vector3($x, 64, $z), $x === 8 && $z === 8 ? VanillaBlocks::NETHERRACK() : VanillaBlocks::OAK_PLANKS(), false);
				}
			}
			$pos = new Vector3(8, 65, 8);
			$world->setBlock($pos, VanillaBlocks::FIRE(), false);
			$world->setWeather($rain, duration: 1000);
			self::assertTrue(self::burn($world, $pos, 300));

			$fires = 0;
			for($x = 5; $x <= 11; ++$x){
				for($z = 5; $z <= 11; ++$z){
					if($world->getBlockAt($x, 65, $z) instanceof Fire){
						++$fires;
					}
				}
			}
			if($rain && !$roof){
				self::assertSame(1, $fires);
			}else{
				self::assertGreaterThan(1, $fires);
			}
		}
	}

	public function testFireTickRuleFreezesFire() : void{
		$world = self::createWorld();
		$world->setGameRule(GameRule::DO_FIRE_TICK, false);
		$pos = new Vector3(8, 65, 8);
		$world->setBlock($pos->down(), VanillaBlocks::STONE(), false);
		$world->setBlock($pos, VanillaBlocks::FIRE(), false);
		$state = $world->getBlock($pos)->getStateId();
		self::assertTrue(self::burn($world, $pos, 200));
		self::assertSame($state, $world->getBlock($pos)->getStateId());

		$world->setGameRule(GameRule::DO_FIRE_TICK, true);
		self::assertFalse(self::burn($world, $pos, 1000));
	}

	public function testDisabledTntStaysInPlace() : void{
		$world = self::createWorld();
		$world->setGameRule(GameRule::TNT_EXPLODES, false);
		$pos = new Vector3(8, 65, 8);
		$world->setBlock($pos, VanillaBlocks::TNT(), false);
		$tnt = $world->getBlock($pos);
		self::assertInstanceOf(\pocketmine\block\TNT::class, $tnt);
		$tnt->ignite();
		self::assertTrue($world->getBlock($pos)->hasSameTypeId(VanillaBlocks::TNT()));
		self::assertCount(0, $world->getEntities());
	}

	/** @param list<Translatable|string> $messages */
	private function sender(array &$messages, World ...$worlds) : CommandSender{
		$manager = self::createStub(WorldManager::class);
		$manager->method("getWorlds")->willReturn($worlds);
		$manager->method("getDefaultWorld")->willReturn($worlds[0] ?? null);
		$server = self::createStub(Server::class);
		$server->method("getWorldManager")->willReturn($manager);
		$server->method("getBroadcastChannelSubscribers")->willReturn([]);
		$sender = self::createStub(CommandSender::class);
		$sender->method("getServer")->willReturn($server);
		$sender->method("getName")->willReturn("Tester");
		$sender->method("hasPermission")->willReturn(true);
		$sender->method("sendMessage")->willReturnCallback(function(Translatable|string $message) use (&$messages) : void{
			$messages[] = $message;
		});
		return $sender;
	}

	public function testGameRuleCommandChangesEveryLoadedWorld() : void{
		$worlds = [self::createWorld(), self::createWorld()];
		$messages = [];
		$sender = $this->sender($messages, ...$worlds);
		$command = new GameRuleCommand();
		$command->execute($sender, "gamerule", ["keepinventory", "true"]);
		$command->execute($sender, "gamerule", ["KeepInventory"]);
		$command->execute($sender, "gamerule", ["keepInventory", "2"]);
		$command->execute($sender, "gamerule", []);
		foreach($worlds as $world){
			self::assertTrue($world->isGameRuleEnabled(GameRule::KEEP_INVENTORY));
		}
		self::assertCount(4, $messages);
		self::assertEquals(KnownTranslationFactory::commands_gamerule_success("keepInventory", "true"), $messages[0]);
		self::assertSame("keepInventory = true", $messages[1]);
		self::assertIsString($messages[3]);
		self::assertStringContainsString("randomTickSpeed = 3", $messages[3]);
	}

	public function testWeatherCommand() : void{
		$world = self::createWorld();
		$messages = [];
		$sender = $this->sender($messages, $world);
		$command = new WeatherCommand();
		$command->execute($sender, "weather", ["thunder", "2"]);
		self::assertTrue($world->isThundering());
		$command->execute($sender, "weather", ["query"]);
		self::assertEquals(KnownTranslationFactory::commands_weather_query(KnownTranslationFactory::commands_weather_query_thunder()), $messages[1]);
		$command->execute($sender, "weather", ["rain"]);
		self::assertTrue($world->isRaining());
		self::assertFalse($world->isThundering());
		$command->execute($sender, "weather", ["clear"]);
		self::assertFalse($world->isRaining());

		$errors = 0;
		foreach([[], ["snow"], ["rain", "-5"], ["rain", "x"], ["query", "1"], ["rain", "1", "2"]] as $args){
			try{
				$command->execute($sender, "weather", $args);
			}catch(InvalidCommandSyntaxException){
				++$errors;
			}
		}
		self::assertSame(6, $errors);
		self::assertCount(4, $messages);
	}
}
