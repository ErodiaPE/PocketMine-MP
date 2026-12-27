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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\tile\Lodestone;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\PositionTrackingDBServerBroadcastPacket as Broadcast;
use pocketmine\Server;
use pocketmine\world\Dimension;
use pocketmine\world\LodestoneTracking;
use pocketmine\world\World;
use Symfony\Component\Filesystem\Filesystem;
use function bin2hex;
use function random_bytes;
use function sys_get_temp_dir;

final class LodestoneCompassTest extends TestCase{
	/** @return iterable<string, array{int, bool, int}> */
	public static function bindingCases() : iterable{
		yield "survival single" => [1, true, 0];
		yield "survival stack" => [4, true, 3];
		yield "creative single" => [1, false, 0];
		yield "creative stack" => [4, false, 4];
	}

	#[DataProvider("bindingCases")]
	public function testBindingPreservesItems(int $count, bool $finiteResources, int $unlinkedCount) : void{
		$item = VanillaItems::COMPASS();
		$item->setCount($count);
		$item->setCustomName("North");
		$item->setLore(["Keep this"]);
		$returned = [];

		Compass::bindToLodestone($item, 123, $finiteResources, $returned);
		if($unlinkedCount === 0){
			self::assertSame([], $returned);
			$linked = $item;
		}else{
			self::assertSame($unlinkedCount, $item->getCount());
			self::assertSame(ItemTypeIds::COMPASS, $item->getTypeId());
			self::assertNull($item->getNamedTag()->getTag(LodestoneCompass::TAG_TRACKING_HANDLE));
			self::assertCount(1, $returned);
			$linked = $returned[0];
		}

		self::assertInstanceOf(LodestoneCompass::class, $linked);
		self::assertSame(1, $linked->getCount());
		self::assertSame("North", $linked->getCustomName());
		self::assertSame(["Keep this"], $linked->getLore());
		self::assertSame(123, $linked->getTrackingHandle());
		$reloaded = Item::nbtDeserialize($linked->nbtSerialize());
		self::assertTrue($linked->equalsExact($reloaded));
		self::assertInstanceOf(LodestoneCompass::class, $reloaded);
		self::assertSame(123, $reloaded->getTrackingHandle());

		$returned = [];
		Compass::bindToLodestone($linked, 123, $finiteResources, $returned);
		self::assertSame([], $returned);
		Compass::bindToLodestone($linked, 456, $finiteResources, $returned);
		self::assertSame([], $returned);
		self::assertInstanceOf(LodestoneCompass::class, $linked);
		self::assertSame(456, $linked->getTrackingHandle());
	}

	public function testTrackingPersistsAndDestroyedHandleIsNeverReused() : void{
		$path = sys_get_temp_dir() . "/pocketmine-lodestone-" . bin2hex(random_bytes(8));
		$server = self::createStub(Server::class);
		$server->method("getOnlinePlayers")->willReturn([]);
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->with(-19, 4)->willReturn(true);
		$world->method("getDimension")->willReturn(Dimension::NETHER);
		$world->method("getFolderName")->willReturn("nether");
		$world->method("getServer")->willReturn($server);
		$coordinates = new Vector3(-299, 86, 74);
		$tile = new Lodestone($world, $coordinates);
		$world->method("getTileAt")->with(-299, 86, 74)->willReturnCallback(static function() use (&$tile) : Lodestone{
			return $tile;
		});

		try{
			$db = new LodestoneTracking($path);
			$handle = $db->track($tile);
			self::assertGreaterThan(0, $handle);
			self::assertSame($handle, $db->track($tile));
			$saved = $tile->saveNBT();
			self::assertSame($handle, $saved->getInt("trackingHandle"));
			self::assertNull($tile->getCleanedNBT());
			unset($db);

			$tile = new Lodestone($world, $coordinates);
			$tile->readSaveData($saved);
			$db = new LodestoneTracking($path);
			$update = $db->query($world, $handle);
			self::assertSame(Broadcast::ACTION_UPDATE, $update->getAction());
			self::assertSame($handle, $update->getTrackingId());
			$root = $update->getNbt()->getRoot();
			self::assertInstanceOf(CompoundTag::class, $root);
			self::assertSame(Dimension::NETHER->value, $root->getInt("dim"));
			self::assertSame($handle, $tile->getSpawnCompound()->getInt("trackingHandle"));
			self::assertSame($handle, $db->track($tile));

			$overworld = self::createMock(World::class);
			$overworld->method("getFolderName")->willReturn("world");
			$overworld->method("getDimension")->willReturn(Dimension::OVERWORLD);
			$overworld->expects(self::never())->method("getTileAt");
			$foreignRoot = $db->query($overworld, $handle)->getNbt()->getRoot();
			self::assertInstanceOf(CompoundTag::class, $foreignRoot);
			self::assertSame(Dimension::NETHER->value, $foreignRoot->getInt("dim"));

			$otherNether = self::createMock(World::class);
			$otherNether->method("getFolderName")->willReturn("other_nether");
			$otherNether->method("getDimension")->willReturn(Dimension::NETHER);
			$otherNether->expects(self::never())->method("getTileAt");
			self::assertSame(Broadcast::ACTION_NOT_FOUND, $db->query($otherNether, $handle)->getAction());

			$db->destroy($tile);
			$tile = new Lodestone($world, $coordinates);
			self::assertGreaterThan($handle, $db->track($tile));
			self::assertSame(Broadcast::ACTION_NOT_FOUND, $db->query($world, $handle)->getAction());
		}finally{
			unset($db);
			(new Filesystem())->remove($path);
		}
	}
}
