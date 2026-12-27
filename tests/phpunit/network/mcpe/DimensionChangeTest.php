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

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Location;
use pocketmine\network\mcpe\handler\SpawnResponsePacketHandler;
use pocketmine\network\mcpe\protocol\ChangeDimensionPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\SetSpawnPositionPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\player\Player;
use pocketmine\player\UsedChunkStatus;
use pocketmine\world\Dimension;
use pocketmine\world\Position;
use pocketmine\world\World;
use function array_filter;
use function array_values;

final class DimensionChangeTest extends TestCase{

	private function world(Dimension $dimension) : World{
		$world = self::createStub(World::class);
		$world->method("getDimension")->willReturn($dimension);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getSpawnLocation")->willReturn(new Position(16, 64, 32, $world));
		return $world;
	}

	/** @return iterable<string, array{Dimension, bool, bool, bool}> */
	public static function destinations() : iterable{
		yield "same dimension" => [Dimension::OVERWORLD, true, false, false];
		yield "different dimension" => [Dimension::NETHER, true, false, false];
		yield "respawning across dimensions" => [Dimension::THE_END, false, false, false];
		yield "ACK before terrain" => [Dimension::THE_END, true, true, false];
		yield "two changes before terrain" => [Dimension::THE_END, true, false, true];
	}

	#[DataProvider('destinations')]
	public function testWorldChangePackets(Dimension $dimension, bool $alive, bool $earlyAck, bool $chained) : void{
		$spawnWorld = $this->world(Dimension::OVERWORLD);
		$destination = $this->world($dimension);
		$location = new Location(16.5, 65.0, 32.5, $destination, 90.0, 0.0);
		$player = new class($location, $spawnWorld->getSpawnLocation(), $alive) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(Location $location, private Position $spawn, private bool $alive){
				$this->location = $location;
			}

			public function getId() : int{ return 42; }

			public function getSpawn() : Position{ return $this->spawn; }

			public function isAlive() : bool{ return $this->alive; }

			public function enter(World $world) : void{
				$this->location = new Location(16.5, 65.0, 32.5, $world, 90.0, 0.0);
				$this->usedChunks = [];
			}

			public function receiveChunk(int $x, int $z) : void{
				$this->usedChunks[World::chunkHash($x, $z)] = UsedChunkStatus::SENT;
			}

			public function __destruct(){}
		};

		$session = new class extends NetworkSession{
			/** @var list<ClientboundPacket> */
			private array $sent = [];

			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(){}

			public function sendDataPacket(ClientboundPacket $packet, bool $immediate = false) : bool{
				$this->sent[] = $packet;
				return true;
			}

			/** @return list<ClientboundPacket> */
			public function takePackets() : array{
				$packets = $this->sent;
				$this->sent = [];
				return $packets;
			}
		};
		(new \ReflectionProperty(NetworkSession::class, "player"))->setValue($session, $player);
		(new \ReflectionProperty(NetworkSession::class, "clientDimension"))->setValue($session, Dimension::OVERWORLD);

		$handler = new SpawnResponsePacketHandler($session, static function() : void{});
		$zero = new BlockPosition(0, 0, 0);
		$ack = PlayerActionPacket::create(42, PlayerAction::DIMENSION_CHANGE_ACK, $zero, $zero, 0);
		self::assertFalse((new SpawnResponsePacketHandler(static function() : void{}))->handlePlayerAction($ack));
		$handler->handlePlayerAction($ack);
		self::assertSame([], $session->takePackets());

		if($chained){
			$player->enter($this->world(Dimension::NETHER));
			$session->onEnterWorld();
			$player->enter($destination);
			$session->takePackets();
		}
		$session->onEnterWorld();
		$sent = $session->takePackets();
		if($chained){
			self::assertInstanceOf(PlayerActionPacket::class, $sent[0]);
			self::assertSame(PlayerAction::DIMENSION_CHANGE_ACK, $sent[0]->action);
		}
		$spawnPackets = array_values(array_filter($sent, static fn($packet) => $packet instanceof SetSpawnPositionPacket));
		self::assertCount(2, $spawnPackets);
		self::assertSame(SetSpawnPositionPacket::TYPE_WORLD_SPAWN, $spawnPackets[0]->spawnType);
		self::assertSame($dimension->value, $spawnPackets[0]->dimension);
		self::assertSame(SetSpawnPositionPacket::TYPE_PLAYER_SPAWN, $spawnPackets[1]->spawnType);
		self::assertSame(Dimension::OVERWORLD->value, $spawnPackets[1]->dimension);

		$changePackets = array_values(array_filter($sent, static fn($packet) => $packet instanceof ChangeDimensionPacket));
		$changingDimension = $dimension !== Dimension::OVERWORLD;
		self::assertCount($changingDimension ? 1 : 0, $changePackets);
		if($changingDimension){
			self::assertSame($changePackets[0], $sent[$chained ? 1 : 0]);
			self::assertSame($dimension->value, $changePackets[0]->dimension);
			self::assertEquals($location->asVector3(), $changePackets[0]->position);
			self::assertSame(!$alive, $changePackets[0]->respawn);
		}

		if($earlyAck || $chained){
			$handler->handlePlayerAction($ack);
		}
		$tick = new \ReflectionMethod(NetworkSession::class, "tickDimensionChange");
		$player->receiveChunk(2, 2);
		if($session->isAwaitingDimensionChangeAck()){
			$tick->invoke($session, $player);
		}
		self::assertSame([], $session->takePackets());
		self::assertSame($changingDimension, $session->isAwaitingDimensionChangeAck());

		if(!$changingDimension){
			return;
		}
		$player->receiveChunk(1, 2);
		$tick->invoke($session, $player);
		self::assertSame(!$earlyAck, $session->isAwaitingDimensionChangeAck());
		$handler->handlePlayerAction($ack);
		$handler->handlePlayerAction($ack);
		self::assertFalse($session->isAwaitingDimensionChangeAck());
		$packets = $session->takePackets();
		self::assertCount(2, $packets);
		[$serverAck, $reset] = $packets;
		self::assertInstanceOf(PlayerActionPacket::class, $serverAck);
		self::assertSame(PlayerAction::DIMENSION_CHANGE_ACK, $serverAck->action);
		self::assertSame(42, $serverAck->actorRuntimeId);
		self::assertInstanceOf(MovePlayerPacket::class, $reset);
		self::assertSame(MovePlayerPacket::MODE_RESET, $reset->mode);
	}
}
