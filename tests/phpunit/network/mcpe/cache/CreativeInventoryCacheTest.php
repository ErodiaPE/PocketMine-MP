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

namespace pocketmine\network\mcpe\cache;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\inventory\CreativeCategory;
use pocketmine\inventory\CreativeGroup;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\lang\Language;
use pocketmine\lang\Translatable;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\CreativeContentPacket;
use pocketmine\network\mcpe\protocol\types\inventory\CreativeItemEntry;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\ObjectSet;
use function array_map;

final class CreativeInventoryCacheTest extends TestCase{

	private const STANDARD_ID = 100;
	private const CUSTOM_ID = 200;

	/** @var Player[] */
	private array $players = [];

	protected function setUp() : void{
		TypeConverter::setInstance(self::converter(self::STANDARD_ID));
	}

	protected function tearDown() : void{
		TypeConverter::reset();
		foreach($this->players as $player){ //the destructor can't clean up incomplete entities
			self::set(Entity::class, $player, "closed", true);
		}
		$this->players = [];
	}

	/** @phpstan-param class-string $class */
	private static function set(string $class, object $object, string $property, mixed $value) : void{
		(new \ReflectionProperty($class, $property))->setValue($object, $value);
	}

	private static function converter(int $id) : TypeConverter{
		$converter = self::createStub(TypeConverter::class);
		$converter->method("coreItemStackToNet")->willReturnCallback(fn(Item $itemStack) => new ItemStack($id, 0, $itemStack->getCount(), 0, ""));
		return $converter;
	}

	private function session(string $lang, string $groupName, TypeConverter $converter) : NetworkSession{
		$language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
		self::set(Language::class, $language, "langName", $lang);
		self::set(Language::class, $language, "lang", ["pocketmine.test.group" => $groupName]);

		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		self::set(Server::class, $server, "language", $language);
		self::set(Server::class, $server, "forceLanguage", false);

		$player = (new \ReflectionClass(Player::class))->newInstanceWithoutConstructor();
		self::set(Player::class, $player, "server", $server);
		self::set(Player::class, $player, "logger", new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$this->players[] = $player;

		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		self::set(NetworkSession::class, $session, "player", $player);
		self::set(NetworkSession::class, $session, "typeConverter", $converter);
		return $session;
	}

	/**
	 * A creative inventory with a group, and a hole at index 1.
	 */
	private static function inventory() : CreativeInventory{
		$inventory = (new \ReflectionClass(CreativeInventory::class))->newInstanceWithoutConstructor();
		self::set(CreativeInventory::class, $inventory, "contentChangedCallbacks", new ObjectSet());

		$group = new CreativeGroup(new Translatable("pocketmine.test.group"), VanillaItems::STICK());
		$inventory->add(VanillaItems::APPLE(), CreativeCategory::ITEMS, $group);
		$inventory->add(VanillaItems::DIAMOND());
		$inventory->add(VanillaItems::STICK());
		$inventory->remove(VanillaItems::DIAMOND());
		return $inventory;
	}

	/** @return int[][] [entry ID, network item ID, group index] */
	private static function items(CreativeContentPacket $packet) : array{
		return array_map(fn(CreativeItemEntry $entry) => [$entry->getEntryId(), $entry->getItem()->getId(), $entry->getGroupId()], $packet->getItems());
	}

	public function testCustomConverterIsUsedAndNotCached() : void{
		$cache = new CreativeInventoryCache();
		$inventory = self::inventory();
		$standard = $this->session("eng", "Blocks", TypeConverter::getInstance());
		$custom = $this->session("eng", "Blocks", self::converter(self::CUSTOM_ID));

		$standardPacket = $cache->buildPacket($inventory, $standard);
		$customPacket = $cache->buildPacket($inventory, $custom);

		self::assertSame([[0, self::CUSTOM_ID, 0], [2, self::CUSTOM_ID, 1]], self::items($customPacket));
		self::assertSame(self::CUSTOM_ID, $customPacket->getGroups()[0]->getIcon()->getId());
		self::assertNotSame($customPacket, $cache->buildPacket($inventory, $custom));
		self::assertSame($standardPacket, $cache->buildPacket($inventory, $standard), "custom sessions must not replace the standard cache");
		self::assertSame([[0, self::STANDARD_ID, 0], [2, self::STANDARD_ID, 1]], self::items($standardPacket));
	}

	public function testChangingContentsInvalidatesAllLanguagesOnce() : void{
		$cache = new CreativeInventoryCache();
		$inventory = self::inventory();
		$english = $this->session("eng", "Blocks", TypeConverter::getInstance());
		$french = $this->session("fra", "Blocs", TypeConverter::getInstance());
		foreach([$english, $french] as $session){
			$cache->buildPacket($inventory, $session);
		}
		for($i = 3; $i <= 5; ++$i){
			$inventory->add(VanillaItems::DIAMOND());
			foreach([$english, $french] as $session){
				self::assertCount($i, $cache->buildPacket($inventory, $session)->getItems());
			}
			self::assertCount(1, $inventory->getContentChangedCallbacks());
		}
	}

	public function testStandardConverterCacheIsPerLanguage() : void{
		$cache = new CreativeInventoryCache();
		$inventory = self::inventory();
		$english = $this->session("eng", "Blocks", TypeConverter::getInstance());
		$french = $this->session("fra", "Blocs", TypeConverter::getInstance());

		$englishPacket = $cache->buildPacket($inventory, $english);
		$frenchPacket = $cache->buildPacket($inventory, $french);

		self::assertSame("Blocks", $englishPacket->getGroups()[0]->getCategoryName());
		self::assertSame("Blocs", $frenchPacket->getGroups()[0]->getCategoryName());
		self::assertSame($englishPacket, $cache->buildPacket($inventory, $english));
		self::assertSame($frenchPacket, $cache->buildPacket($inventory, $french));
	}
}
