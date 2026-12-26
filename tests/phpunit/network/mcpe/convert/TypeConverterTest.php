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

namespace pocketmine\network\mcpe\convert;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\item\ItemTypeNames;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackExtraData;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackExtraDataShield;

final class TypeConverterTest extends TestCase{

	public function testCoreItemStackToNetPreservesEnchantedItemWithoutMutatingNbt() : void{
		$converter = new TypeConverter();
		$sword = VanillaItems::DIAMOND_SWORD()
			->setCustomName("Erodia Blade")
			->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 5))
			->addEnchantment(new EnchantmentInstance(VanillaEnchantments::UNBREAKING(), 3));

		$net = $converter->coreItemStackToNet($sword);
		$decoded = $converter->netItemStackToCore($net);

		self::assertTrue($sword->equalsExact($decoded));
		self::assertSame("Erodia Blade", $decoded->getCustomName());
		self::assertSame(5, $decoded->getEnchantmentLevel(VanillaEnchantments::SHARPNESS()));
	}

	public function testCoreItemStackToNetStripsBlockEntityTagWithoutMutatingOriginal() : void{
		$converter = new TypeConverter();
		$chest = VanillaBlocks::CHEST()->asItem();
		$chest->setCustomBlockData(CompoundTag::create()->setString("CustomTileField", "secret"));

		$net = $converter->coreItemStackToNet($chest);
		$decoded = $converter->netItemStackToCore($net);

		self::assertNotNull($chest->getNamedTag()->getTag(Item::TAG_BLOCK_ENTITY_TAG));
		self::assertNull($decoded->getNamedTag()->getTag(Item::TAG_BLOCK_ENTITY_TAG));
		self::assertNotNull($decoded->getNamedTag()->getTag("___FullNbtHash___"));
	}

	public function testCoreItemStackToNetUnmappedItemDoesNotMutateOriginalTag() : void{
		$converter = new TypeConverter();
		$unmapped = (new Item(new ItemIdentifier(ItemTypeIds::newId()), "Unmapped"))
			->setCustomName("Custom Unmapped");

		$net = $converter->coreItemStackToNet($unmapped);
		$decoded = $converter->netItemStackToCore($net);

		self::assertNull($unmapped->getNamedTag()->getTag("___Id___"));
		self::assertNotNull($decoded->getNamedTag()->getTag("___Id___"));
		self::assertSame("Custom Unmapped", $decoded->getCustomName());
	}

	public function testDeserializeItemStackExtraDataShieldAndCanPlaceOn() : void{
		$converter = new TypeConverter();
		$shieldId = $converter->getItemTypeDictionary()->fromStringId(ItemTypeNames::SHIELD);
		$shieldWriter = new ByteBufferWriter();
		(new ItemStackExtraDataShield(CompoundTag::create()->setInt("k", 9), ["minecraft:oak_planks"], [], 42))->write($shieldWriter);
		$shieldExtra = $converter->deserializeItemStackExtraData($shieldWriter->getData(), $shieldId);
		self::assertInstanceOf(ItemStackExtraDataShield::class, $shieldExtra);
		self::assertSame(42, $shieldExtra->getBlockingTick());
		self::assertSame(["minecraft:oak_planks"], $shieldExtra->getCanPlaceOn());
		self::assertSame(9, $shieldExtra->getNbt()?->getInt("k"));

		$rawWriter = new ByteBufferWriter();
		(new ItemStackExtraData(CompoundTag::create()->setInt("k", 7), ["minecraft:stone"], ["minecraft:dirt"]))->write($rawWriter);
		$decodedExtra = $converter->deserializeItemStackExtraData($rawWriter->getData(), 1);
		self::assertSame(["minecraft:stone"], $decodedExtra->getCanPlaceOn());
		self::assertSame(["minecraft:dirt"], $decodedExtra->getCanDestroy());
		self::assertSame(7, $decodedExtra->getNbt()?->getInt("k"));
	}

	public function testDeserializeItemStackExtraDataRejectsOversizedNbtList() : void{
		$converter = new TypeConverter();
		// 15-byte malicious item extraData claiming TAG_List of 0x7fffffff bytes.
		$malicious = "\xff\xff\x01\x0a\x00\x00\x09\x01\x00a\x01\xff\xff\xff\x7f";
		$this->expectException(PacketDecodeException::class);
		$converter->deserializeItemStackExtraData($malicious, 1);
	}
}
