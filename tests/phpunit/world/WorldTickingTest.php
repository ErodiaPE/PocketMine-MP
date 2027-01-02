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
use pocketmine\math\Facing;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\PacketBroadcaster;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\utils\ReversePriorityQueue;
use pocketmine\world\format\Chunk;
use function array_chunk;

final class WorldTickingTest extends TestCase{

	private static function world() : World{
		return (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
	}

	public function testChunkLoadResumesPressedButtonsAndBothSidesOfTheBoundary() : void{
		$world = self::world();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturn(80);
		$west = new Chunk([], true);
		$east = new Chunk([], true);
		$west->setBlockStateId(15, -20, 7, VanillaBlocks::VINES()->setFaces([Facing::EAST])->getStateId());
		$east->setBlockStateId(0, -20, 7, VanillaBlocks::COBBLESTONE_WALL()->getStateId());
		$east->setBlockStateId(5, 65, 7, VanillaBlocks::OAK_BUTTON()->setPressed(true)->getStateId());
		$east->setBlockStateId(6, 65, 7, VanillaBlocks::OAK_BUTTON()->getStateId());
		$east->setBlockStateId(7, 65, 7, VanillaBlocks::COBBLESTONE_WALL()->getStateId());
		foreach([
			"server" => $server,
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"minY" => World::Y_MIN,
			"maxY" => World::Y_MAX,
			"chunks" => [World::chunkHash(-1, 0) => $west, World::chunkHash(0, 0) => $east],
			"scheduledBlockUpdateQueue" => new ReversePriorityQueue(),
			"neighbourBlockUpdateQueue" => new \SplQueue()
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
		}
		$restore = new \ReflectionMethod(World::class, "resumeChunkBlockUpdates");
		$restore->invoke($world, 0, 0, $east);
		$restore->invoke($world, 0, 0, $east);
		self::assertSame([World::blockHash(5, 65, 7) => 110], (new \ReflectionProperty(World::class, "scheduledBlockUpdateQueueIndex"))->getValue($world));
		$pending = (new \ReflectionProperty(World::class, "neighbourBlockUpdateQueueIndex"))->getValue($world);
		self::assertIsArray($pending);
		self::assertCount(2, $pending);
		self::assertArrayHasKey(World::blockHash(-1, -20, 7), $pending);
		self::assertArrayHasKey(World::blockHash(0, -20, 7), $pending);
	}

	public function testEntityMovementsAreGroupedInOrder() : void{
		Timings::init();
		$sent = new \ArrayObject();
		$broadcaster = self::createStub(PacketBroadcaster::class);
		$broadcaster->method("broadcastPackets")->willReturnCallback(function(array $recipients, array $packets) use ($sent) : void{
			$sent->append($packets);
		});
		$session = self::createStub(NetworkSession::class);
		$session->method("getBroadcaster")->willReturn($broadcaster);
		$player = new class($session) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(private NetworkSession $session){}

			public function isConnected() : bool{ return true; }

			public function getNetworkSession() : NetworkSession{ return $this->session; }

			public function __destruct(){}
		};
		/** @var ClientboundPacket[] $packets */
		$packets = [];
		for($i = 0; $i < 4; ++$i){
			$packets[] = SetTimePacket::create($i);
		}

		$world = self::world();
		$world->broadcastEntityMovement([1 => $player], $packets[0], false);
		self::assertCount(1, $sent, "Nothing would flush it outside the entity tick");

		(new \ReflectionProperty(World::class, "tickingEntities"))->setValue($world, true);
		$world->broadcastEntityMovement([1 => $player], $packets[1], false);
		$world->broadcastEntityMovement([1 => $player], $packets[2], false);
		$world->broadcastEntityMovement([], $packets[2], false);
		self::assertCount(1, $sent);
		$world->broadcastEntityMovement([1 => $player], $packets[3], true);
		self::assertSame([[$packets[0]], [$packets[1], $packets[2]], [$packets[3]]], $sent->getArrayCopy());
		$world->flushEntityMovements();
		self::assertCount(3, $sent);

		foreach([200, 201, 401] as $size){
			$sent->exchangeArray([]);
			$expected = [];
			for($i = 0; $i < $size; ++$i){
				$packet = SetTimePacket::create($i);
				$expected[] = $packet;
				$world->broadcastEntityMovement([1 => $player], $packet, false);
			}
			$world->flushEntityMovements();
			self::assertSame(array_chunk($expected, 200), $sent->getArrayCopy());
		}
	}

	public function testNewRandomTickedBlocksAreFoundInTime() : void{
		$world = self::world();
		$chunk = new Chunk([], true);
		$grass = VanillaBlocks::GRASS()->getStateId();
		foreach([
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"minY" => World::Y_MIN,
			"maxY" => World::Y_MAX,
			"chunks" => [World::chunkHash(-3, 2) => $chunk],
			"randomTickBlocksId" => 1,
			"randomTickBlocks" => [$grass => true],
			"gameRules" => new GameRules(0)
		] as $name => $value){
			(new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		}
		$tick = new \ReflectionMethod(World::class, "tickChunk");
		$list = new \ReflectionProperty(World::class, "randomTickSubChunks");

		$tick->invoke($world, -3, 2, 1);
		self::assertSame([World::chunkHash(-3, 2) => []], $list->getValue($world));

		$chunk->setBlockStateId(0, -60, 0, $grass);
		$chunk->setBlockStateId(0, 70, 0, $grass);
		for($i = 2; $i < 22; ++$i){
			$tick->invoke($world, -3, 2, $i);
		}
		self::assertSame([World::chunkHash(-3, 2) => [-4, 4]], $list->getValue($world));
		self::assertSame($grass, $world->getBlockStateIdAt(-48, 70, 32));
		self::assertNull($world->getBlockStateIdAt(0, 70, 0));
		self::assertNull($world->getBlockStateIdAt(-48, World::Y_MAX, 32));
	}
}
