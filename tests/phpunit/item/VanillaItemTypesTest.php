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

namespace pocketmine\item;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\BannerPatternType;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\utils\RecordType;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\enchantment\ItemEnchantmentTags;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\network\mcpe\protocol\RecordStartedPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\PlayerStubTrait;
use pocketmine\utils\Utils;
use pocketmine\world\sound\RecordSound;
use function str_ends_with;

final class VanillaItemTypesTest extends TestCase{
	use PlayerStubTrait;

	public function testEverySpawnEggUsesTheSpawnEggContract() : void{
		$canSpawn = [];
		$count = 0;
		foreach(Utils::stringifyKeys(VanillaItems::getAll()) as $name => $item){
			if(!str_ends_with($name, "_SPAWN_EGG")){
				continue;
			}

			self::assertInstanceOf(VanillaSpawnEgg::class, $item);
			if($item->canSpawnEntity()){
				$canSpawn[$name] = $item->getEntityTypeId();
			}
			$count++;
		}
		self::assertSame(91, $count);
		self::assertEquals([
			"HAPPY_GHAST_SPAWN_EGG" => EntityIds::HAPPY_GHAST,
			"SQUID_SPAWN_EGG" => EntityIds::SQUID,
			"VILLAGER_SPAWN_EGG" => EntityIds::VILLAGER,
			"ZOMBIE_SPAWN_EGG" => EntityIds::ZOMBIE
		], $canSpawn);
		self::assertSame(EntityIds::EVOCATION_ILLAGER, VanillaItems::EVOKER_SPAWN_EGG()->getEntityTypeId());
		self::assertSame(EntityIds::TROPICALFISH, VanillaItems::TROPICAL_FISH_SPAWN_EGG()->getEntityTypeId());
	}

	public function testUnsupportedSpawnEggLeavesTheStackIntact() : void{
		$egg = VanillaItems::COW_SPAWN_EGG()->setCount(3);
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturnCallback(static fn() => self::fail("A spawn egg without a factory should not access the world"));
		$block = VanillaBlocks::AIR();

		$returnedItems = [];
		self::assertSame(ItemUseResult::NONE, $egg->onInteractBlock($player, $block, $block, Facing::UP, Vector3::zero(), $returnedItems));
		self::assertSame(3, $egg->getCount());
		self::assertSame([], $returnedItems);
	}

	public function testEquipmentUsesItsExistingEnchantmentTags() : void{
		$types = [
			[VanillaItems::BRUSH(), Brush::class, ItemEnchantmentTags::BRUSH, 64],
			[VanillaItems::CROSSBOW(), Crossbow::class, ItemEnchantmentTags::CROSSBOW, 465],
			[VanillaItems::ELYTRA(), Elytra::class, ItemEnchantmentTags::ELYTRA, 432],
			[VanillaItems::SHIELD(), Shield::class, ItemEnchantmentTags::SHIELD, 336]
		];

		foreach($types as [$item, $expectedClass, $expectedTag, $durability]){
			self::assertSame($expectedClass, $item::class);
			self::assertSame([$expectedTag], $item->getEnchantmentTags());
			self::assertSame($durability, $item->getMaxDurability());
			self::assertSame(1, $item->getMaxStackSize());
		}

		self::assertSame(6, VanillaItems::MACE()->getAttackPoints());
		self::assertSame(EntityIds::STRIDER, VanillaItems::WARPED_FUNGUS_ON_A_STICK()->getEntityTypeId());
		self::assertSame(EntityIds::PIG, VanillaItems::CARROT_ON_A_STICK()->getEntityTypeId());
	}

	public function testSpecializedVariantsKeepTheirTypeData() : void{
		self::assertSame(EntityIds::TROPICALFISH, VanillaItems::TROPICAL_FISH_BUCKET()->getEntityTypeId());
		self::assertSame(1, VanillaItems::TROPICAL_FISH_BUCKET()->getMaxStackSize());
		self::assertSame(EntityIds::HORSE, VanillaItems::LEATHER_HORSE_ARMOR()->getEntityTypeId());
		self::assertSame(EntityIds::NAUTILUS, VanillaItems::NETHERITE_NAUTILUS_ARMOR()->getEntityTypeId());
		self::assertSame(VanillaArmorMaterials::NETHERITE(), VanillaItems::NETHERITE_NAUTILUS_ARMOR()->getMaterial());
		self::assertTrue(VanillaItems::NETHERITE_NAUTILUS_ARMOR()->isFireProof());
		self::assertFalse(VanillaItems::DIAMOND_NAUTILUS_ARMOR()->isFireProof());
		self::assertSame(BannerPatternType::CURLY_BORDER, VanillaItems::BORDURE_INDENTED_BANNER_PATTERN()->getPatternType());
		self::assertSame(BannerPatternType::BRICKS, VanillaItems::FIELD_MASONED_BANNER_PATTERN()->getPatternType());
		self::assertSame(DyeColor::RED, VanillaItems::RED_HARNESS()->getColor());
		self::assertSame(DyeColor::BLUE, VanillaItems::BLUE_BUNDLE()->getColor());
		self::assertNull(VanillaItems::BUNDLE()->getColor());
	}

	public function testNewDiscsUseJukeboxRecordSounds() : void{
		$types = [
			[VanillaItems::MUSIC_DISC_BOUNCE(), RecordType::DISK_BOUNCE, LevelSoundEvent::RECORD_BOUNCE, "record_bounce"],
			[VanillaItems::MUSIC_DISC_FLURRY(), RecordType::DISK_FLURRY, LevelSoundEvent::RECORD_FLURRY, "record_flurry"],
			[VanillaItems::MUSIC_DISC_TEARS(), RecordType::DISK_TEARS, LevelSoundEvent::RECORD_TEARS, "record_tears"]
		];

		foreach($types as [$record, $recordType, $soundName, $alias]){
			self::assertSame($recordType, $record->getRecordType());
			self::assertSame($record->getTypeId(), StringToItemParser::getInstance()->parse($alias)?->getTypeId());
			[$startSound, $startRecord] = (new RecordSound($recordType, 123))->encode(Vector3::zero());
			self::assertInstanceOf(PlaySoundPacket::class, $startSound);
			self::assertSame($soundName, $startSound->soundName);
			self::assertSame(123, $startSound->serverSoundHandle);
			self::assertInstanceOf(RecordStartedPacket::class, $startRecord);
		}
	}
}
