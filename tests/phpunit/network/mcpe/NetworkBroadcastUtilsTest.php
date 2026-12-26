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

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\player\Player;
use pocketmine\timings\Timings;
use function spl_object_id;

final class NetworkBroadcastUtilsTest extends TestCase{

	private static function player(?NetworkSession $session) : Player{
		return new class($session) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(private ?NetworkSession $session){}

			public function isConnected() : bool{
				return $this->session !== null;
			}

			public function getNetworkSession() : NetworkSession{
				return $this->session ?? throw new \LogicException("Disconnected player");
			}

			public function __destruct(){}
		};
	}

	public function testGroupsConnectedSessionsAndEliminatesDuplicates() : void{
		Timings::init();
		$packets = [SetTimePacket::create(100)];
		$offline = self::player(null);
		self::assertFalse(NetworkBroadcastUtils::broadcastPackets([$offline], $packets));

		$players = [$offline];
		foreach([1, 2] as $size){
			$broadcaster = $this->createMock(PacketBroadcaster::class);
			$targets = [];
			for($i = 0; $i < $size; ++$i){
				$session = self::createStub(NetworkSession::class);
				$session->method("getBroadcaster")->willReturn($broadcaster);
				$targets[spl_object_id($session)] = $session;
				$player = self::player($session);
				$players[] = $player;
				$players[] = $player;
			}
			$broadcaster->expects(self::once())->method("broadcastPackets")->with(self::identicalTo($targets), $packets);
		}
		self::assertTrue(NetworkBroadcastUtils::broadcastPackets($players, $packets));
	}
}
