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
use pocketmine\item\enchantment\EnchantingOption;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\network\mcpe\protocol\PlayerEnchantOptionsPacket;

final class EnchantingOptionsTest extends TestCase{

	public function testDisabledAndExpiredRowsCannotBeSelected() : void{
		$packets = [];
		$session = self::createStub(NetworkSession::class);
		$session->method("sendDataPacket")->willReturnCallback(static function(PlayerEnchantOptionsPacket $packet) use (&$packets) : bool{
			$packets[] = $packet;
			return true;
		});
		$manager = (new \ReflectionClass(InventoryManager::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(InventoryManager::class, "session"))->setValue($manager, $session);

		$disabled = new EnchantingOption(0, "", []);
		$enabled = new EnchantingOption(30, "test", [new EnchantmentInstance(VanillaEnchantments::UNBREAKING(), 3)]);
		$manager->syncEnchantingTableOptions([$disabled, $disabled, $enabled]);
		$rows = $packets[0]->getOptions();
		self::assertCount(3, $rows);
		self::assertNull($manager->getEnchantingTableOptionIndex($rows[0]->getOptionId()));
		self::assertNull($manager->getEnchantingTableOptionIndex($rows[1]->getOptionId()));
		self::assertSame(30, $rows[2]->getCost());
		$id = $rows[2]->getOptionId();
		self::assertSame(2, $manager->getEnchantingTableOptionIndex($id));

		$manager->syncEnchantingTableOptions([]);
		self::assertSame([], $packets[1]->getOptions());
		self::assertNull($manager->getEnchantingTableOptionIndex($id));
	}
}
