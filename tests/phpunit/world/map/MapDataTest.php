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

namespace pocketmine\world\map;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Location;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\FilledMap;
use pocketmine\item\Item;
use pocketmine\item\ItemUseResult;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\mcpe\protocol\MapInfoRequestPacket;
use pocketmine\PlayerStubTrait;
use pocketmine\Server;
use pocketmine\world\Dimension;
use pocketmine\world\format\Chunk;
use pocketmine\world\Position;
use pocketmine\world\World;
use Symfony\Component\Filesystem\Filesystem;
use function bin2hex;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class MapDataTest extends TestCase{
	use PlayerStubTrait;

	/** @return iterable<string, array{bool}> */
	public static function locatorTypes() : iterable{
		yield "regular" => [false];
		yield "locator" => [true];
	}

	#[DataProvider("locatorTypes")]
	public function testOpeningConsumesOneEmptyMapAndPersistsTheId(bool $locator) : void{
		$path = sys_get_temp_dir() . "/pocketmine-map-" . bin2hex(random_bytes(8)) . "/";
		mkdir($path);
		try{
			$server = self::createStub(Server::class);
			$server->method("getDataPath")->willReturn($path);
			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$world->method("getFolderName")->willReturn("other_world");
			$world->method("getDimension")->willReturn(Dimension::THE_END);
			$player = self::createPlayerStub();
			$player->method("getServer")->willReturn($server);
			$player->method("getPosition")->willReturn(new Position(-65.5, 65, 64.5, $world));

			$empty = VanillaItems::EMPTY_MAP()->setLocator($locator)->setCount(3);
			$returned = [];
			self::assertSame(ItemUseResult::SUCCESS, $empty->onClickAir($player, Vector3::zero(), $returned));
			self::assertSame(2, $empty->getCount());
			self::assertCount(1, $returned);
			$filled = Item::nbtDeserialize($returned[0]->nbtSerialize());
			self::assertInstanceOf(FilledMap::class, $filled);
			self::assertSame($locator, $filled->isLocator());
			$id = $filled->getMapId();
			self::assertNotNull($id);

			$map = (new MapStore($path . "maps"))->get($id);
			self::assertNotNull($map);
			self::assertSame("other_world", $map->world);
			self::assertSame(Dimension::THE_END, $map->dimension);
			self::assertSame(-128, $map->centerX);
			self::assertSame(128, $map->centerZ);
			self::assertSame($locator, $map->locator);
		}finally{
			(new Filesystem())->remove($path);
		}
	}

	public function testTerrainPersistsAndPacketContainsOnlyTheChangedChunk() : void{
		$path = sys_get_temp_dir() . "/pocketmine-map-" . bin2hex(random_bytes(8));
		try{
			$store = new MapStore($path);
			$map = $store->create("world", Dimension::OVERWORLD, 0, 0, true);
			$oldRevision = $map->getRevision();
			$chunk = new Chunk([], false);
			$chunk->setBlockStateId(0, 15, 0, VanillaBlocks::GRASS()->getStateId());
			$chunk->setBlockStateId(0, 16, 0, VanillaBlocks::GLASS()->getStateId());
			$chunk->setBlockStateId(1, 15, 0, VanillaBlocks::WATER()->getStateId());
			$map->sampleChunk($chunk, -1, 0);
			self::assertSame($oldRevision, $map->getRevision());
			$chunk->setPopulated();
			$map->sampleChunk($chunk, -5, 0);
			self::assertSame($oldRevision, $map->getRevision());
			$map->sampleChunk($chunk, -1, 0);
			self::assertNotSame($oldRevision, $map->getRevision());

			$packet = $map->createPacket($oldRevision, $map->marker(-16.5, 10, 90), 23);
			$writer = new ByteBufferWriter();
			$packet->encode($writer);
			$packet = new ClientboundMapItemDataPacket();
			$packet->decode(new ByteBufferReader($writer->getData()));
			self::assertSame($map->id, $packet->mapId);
			self::assertSame(48, $packet->xOffset);
			self::assertSame(64, $packet->yOffset);
			self::assertNotNull($packet->colors);
			self::assertSame(16, $packet->colors->getWidth());
			$pixels = $packet->colors->getPixels();
			self::assertSame(0x7fb238ff, $pixels[0][0]->toRGBA());
			self::assertSame(0x4040ffff, $pixels[0][1]->toRGBA());
			self::assertSame(0, $pixels[0][2]->toRGBA());
			self::assertNotNull($packet->decorations);
			self::assertCount(1, $packet->decorations);
			self::assertNotNull($packet->trackedEntities);
			self::assertCount(1, $packet->trackedEntities);
			self::assertSame(223, $packet->decorations[0]->getXOffset());
			self::assertSame(20, $packet->decorations[0]->getYOffset());
			self::assertSame(4, $packet->decorations[0]->getRotation());
			self::assertSame(23, $packet->trackedEntities[0]->actorUniqueId);

			$store->saveWorld("world");
			self::assertFalse($map->isDirty());
			$loaded = (new MapStore($path))->get($map->id);
			self::assertNotNull($loaded);
			$packet = $loaded->createPacket(null, null, 23);
			self::assertNotNull($packet->colors);
			self::assertSame(0x7fb238ff, $packet->colors->getPixels()[64][48]->toRGBA());
			self::assertSame([], $packet->decorations);
			self::assertNull($loaded->createPacket($loaded->getRevision(), null, 23)->colors);
			$loaded->sampleChunk($chunk, -1, 0);
			self::assertFalse($loaded->isDirty());
		}finally{
			(new Filesystem())->remove($path);
		}
	}

	public function testMapShowsTerrainImmediatelyAndReachesTheCorners() : void{
		$path = sys_get_temp_dir() . "/pocketmine-map-" . bin2hex(random_bytes(8)) . "/";
		mkdir($path);
		try{
			$server = self::createStub(Server::class);
			$server->method("getDataPath")->willReturn($path);
			$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));
			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$world->method("getFolderName")->willReturn("world");
			$world->method("getDimension")->willReturn(Dimension::OVERWORLD);
			$chunk = new Chunk([], true);
			$chunk->setBlockStateId(0, 64, 0, VanillaBlocks::GRASS()->getStateId());
			$world->method("getChunk")->willReturnCallback(static function(int $x, int $z) use ($chunk) : ?Chunk{
				return ($x === 0 && $z === 0) || ($x === -4 && $z === 3) ? $chunk : null;
			});
			$player = self::createPlayerStub();
			$player->method("getServer")->willReturn($server);
			$player->method("getPosition")->willReturn(new Position(0, 64, 0, $world));
			$player->method("getLocation")->willReturn(new Location(0, 64, 0, $world, 0, 0));
			$player->method("getInventory")->willReturn($inventory = new PlayerInventory($player));
			$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
			$packets = [];
			$session = self::createStub(NetworkSession::class);
			$session->method("sendDataPacket")->willReturnCallback(static function(ClientboundMapItemDataPacket $packet) use (&$packets) : bool{
				$packets[] = $packet;
				return true;
			});
			$player->method("getNetworkSession")->willReturn($session);
			$item = MapManager::createFor($player, false);
			self::assertNotNull($item);
			$inventory->setItemInHand($item);
			$id = $item->getMapId();
			self::assertNotNull($id);
			MapManager::request($player, $id);
			self::assertCount(1, $packets);
			self::assertSame(0x7fb238ff, $packets[0]->colors?->getPixels()[64][64]->toRGBA());
			for($tick = 1; $tick <= 132; ++$tick){
				MapManager::tickPlayer($player, $tick);
			}
			self::assertCount(3, $packets);
			self::assertSame(0, $packets[2]->xOffset);
			self::assertSame(112, $packets[2]->yOffset);
			self::assertSame(0x7fb238ff, $packets[2]->colors?->getPixels()[0][0]->toRGBA());
		}finally{
			(new Filesystem())->remove($path);
		}
	}

	public function testOnlyLocatorMapsHaveMarkers() : void{
		$normal = MapData::create(1, "world", Dimension::OVERWORLD, 0, 0, false);
		$locator = MapData::create(2, "world", Dimension::OVERWORLD, 0, 0, true);
		self::assertNull($normal->marker(0, 0, 0));
		self::assertSame([0, 0, 0, 0], $locator->marker(0, 0, 0));
		self::assertSame([6, 0, 127, 128], $locator->marker(500, -500, 90));
	}

	public function testRequestRequiresPossessionAndHasABoundedReplyRate() : void{
		$path = sys_get_temp_dir() . "/pocketmine-map-" . bin2hex(random_bytes(8)) . "/";
		mkdir($path);
		try{
			$store = new MapStore($path . "maps");
			$map = $store->create("world", Dimension::OVERWORLD, 0, 0, false);
			$otherMap = $store->create("world", Dimension::OVERWORLD, 0, 0, false);
			$server = self::createStub(Server::class);
			$server->method("getDataPath")->willReturn($path);
			$tick = 40;
			$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
			$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));

			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$world->method("getFolderName")->willReturn("world");
			$world->method("getDimension")->willReturn(Dimension::OVERWORLD);
			$player = self::createPlayerStub();
			$player->method("getServer")->willReturn($server);
			$player->method("getLocation")->willReturn(new Location(0, 64, 0, $world, 0, 0));
			$player->method("getInventory")->willReturn($inventory = new PlayerInventory($player));
			$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
			$held = VanillaItems::FILLED_MAP();
			$held->setMap($map->id, false);
			$inventory->setItemInHand($held);

			$session = $this->createMock(NetworkSession::class);
			$session->expects(self::exactly(4))->method("sendDataPacket")->with(self::callback(
				static fn(ClientboundMapItemDataPacket $packet) : bool => $packet->mapId === $map->id
			))->willReturn(true);
			$player->method("getNetworkSession")->willReturn($session);
			$handler = new InGamePacketHandler($player, $session, self::createStub(InventoryManager::class));
			self::assertTrue($handler->handleMapInfoRequest(MapInfoRequestPacket::create($otherMap->id, [])));
			for($i = 0; $i < 10; ++$i){
				self::assertTrue($handler->handleMapInfoRequest(MapInfoRequestPacket::create($map->id, [])));
			}
			$tick += 20;
			self::assertTrue($handler->handleMapInfoRequest(MapInfoRequestPacket::create($map->id, [])));
		}finally{
			(new Filesystem())->remove($path);
		}
	}
}
