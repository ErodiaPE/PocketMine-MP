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
use pocketmine\network\mcpe\handler\SpawnResponsePacketHandler;
use pocketmine\network\mcpe\protocol\ClientCacheBlobStatusPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;

final class SpawnResponseCompatibilityTest extends TestCase{
	public function testAxolotlAndErodiaCallingConventions() : void{
		$calls = 0;
		$callback = static function() use (&$calls) : void{
			++$calls;
		};
		$session = $this->createMock(NetworkSession::class);
		$session->expects(self::exactly(2))->method("onClientChunkBlobStatus")->with([1], [2])->willReturn(true);
		foreach([
			new SpawnResponsePacketHandler($callback),
			new SpawnResponsePacketHandler(responseCallback: $callback),
			new SpawnResponsePacketHandler($session, $callback),
			new SpawnResponsePacketHandler(responseCallback: $callback, session: $session)
		] as $i => $handler){
			self::assertSame($i >= 2, $handler->handleClientCacheBlobStatus(ClientCacheBlobStatusPacket::create([1], [2])));
			self::assertTrue($handler->handleSetLocalPlayerAsInitialized(SetLocalPlayerAsInitializedPacket::create(1)));
		}
		self::assertSame(4, $calls);
	}
}
