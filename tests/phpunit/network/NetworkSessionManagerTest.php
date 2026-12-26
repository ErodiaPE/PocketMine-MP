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

namespace pocketmine\network;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\NetworkSession;

final class NetworkSessionManagerTest extends TestCase{

	public function testCustomSessionKeepsParameterlessTick() : void{
		$session = new class extends NetworkSession{
			public int $ticks = 0;

			/** @phpstan-ignore constructor.missingParentCall (test double) */
			public function __construct(){}

			public function tick() : void{
				++$this->ticks;
			}
		};
		$manager = new NetworkSessionManager();
		$manager->add($session);
		$manager->tick();
		self::assertSame(1, $session->ticks);
	}
}
