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
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\AvailableActorIdentifiersPacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\player\PlayerInfo;
use pocketmine\timings\Timings;

final class SharedDataPacketTest extends TestCase{

	private static function session() : NetworkSession{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		foreach([
			"info" => (new \ReflectionClass(PlayerInfo::class))->newInstanceWithoutConstructor(),
			"loggedIn" => true
		] as $name => $value){
			(new \ReflectionProperty(NetworkSession::class, $name))->setValue($session, $value);
		}
		return $session;
	}

	private static function encode(AvailableActorIdentifiersPacket $packet, bool $shared) : mixed{
		$session = self::session();
		if($shared){
			$session->sendSharedDataPacket($packet);
		}else{
			$session->sendDataPacket($packet);
		}
		return (new \ReflectionProperty(NetworkSession::class, "sendBuffer"))->getValue($session);
	}

	public function testModifiedPacketIsEncodedAgain() : void{
		Timings::init();
		$packet = AvailableActorIdentifiersPacket::create(new CacheableNbt(CompoundTag::create()->setString("a", "b")));
		$original = self::encode($packet, false);
		self::assertNotEmpty($original);
		self::assertSame($original, self::encode($packet, true));
		self::assertSame($original, self::encode($packet, true));

		//plugins can do this to add custom entities
		$packet->identifiers = new CacheableNbt(CompoundTag::create()->setString("a", "c"));
		self::assertNotSame($original, self::encode($packet, true));
		self::assertSame(self::encode($packet, false), self::encode($packet, true));
	}
}
