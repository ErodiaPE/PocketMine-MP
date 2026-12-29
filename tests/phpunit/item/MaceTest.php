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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use pocketmine\world\Position;
use pocketmine\world\World;

final class MaceTest extends TestCase{

	/** @return iterable<string, array{bool, bool, float, string, bool}> */
	public static function impacts() : iterable{
		yield "grounded at five blocks" => [true, true, 5.0, LevelSoundEvent::MACE_SMASH_GROUND, true];
		yield "heavy impact" => [true, true, 5.1, LevelSoundEvent::MACE_HEAVY_SMASH_GROUND, true];
		yield "airborne target" => [false, false, 6.0, LevelSoundEvent::MACE_SMASH_AIR, false];
		yield "at the edge of a block" => [true, false, 3.0, LevelSoundEvent::MACE_SMASH_GROUND, false];
	}

	#[DataProvider("impacts")]
	public function testSmashBroadcastsBedrockSoundAndGroundDust(bool $grounded, bool $supported, float $fall, string $sound, bool $dust) : void{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods([
			"getViewersForPosition", "getNearbyEntities", "broadcastPacketToViewers", "getBlockCollisionBoxes"
		])->getMock();
		$world->method("getBlockCollisionBoxes")->willReturn($supported ? [new AxisAlignedBB(0, 63, 0, 1, 64, 1)] : []);
		$center = new Position(0.5, 64.0, 0.5, $world);
		$target = self::createStub(MaceTestTarget::class);
		$target->method("getPosition")->willReturn($center);
		$target->method("getWorld")->willReturn($world);
		$target->method("isOnGround")->willReturn($grounded);
		$target->method("getBoundingBox")->willReturn(AxisAlignedBB::one());
		$attacker = $this->createAttacker($world);
		$attacker->expects(self::once())->method("resetFallDistance");
		$attacker->expects(self::once())->method("setMotion")->with(new Vector3(0.25, 0.0, 0.0))->willReturn(true);

		$packets = [];
		$world->expects(self::exactly($dust ? 2 : 1))->method("broadcastPacketToViewers")->willReturnCallback(
			static function(Vector3 $position, ClientboundPacket $packet) use (&$packets, $center) : void{
				self::assertTrue($center->equals($position));
				$writer = new ByteBufferWriter();
				$packet->encode($writer);
				$decoded = match(true){
					$packet instanceof LevelSoundEventPacket => new LevelSoundEventPacket(),
					$packet instanceof LevelEventPacket => new LevelEventPacket(),
					default => self::fail("Unexpected smash packet " . $packet::class)
				};
				$decoded->decode(new ByteBufferReader($writer->getData()));
				$packets[] = $decoded;
			}
		);
		VanillaItems::MACE()->onSmash($attacker, $target, $fall);

		self::assertInstanceOf(LevelSoundEventPacket::class, $packets[0]);
		self::assertSame($sound, $packets[0]->sound);
		if($dust){
			self::assertInstanceOf(LevelEventPacket::class, $packets[1]);
			self::assertSame(9815, $packets[1]->eventId);
			self::assertSame(0, $packets[1]->eventData);
			self::assertNotNull($packets[1]->position);
			self::assertTrue($center->equals($packets[1]->position));
		}
	}

	/** @return iterable<string, array{int, float}> */
	public static function burstLevels() : iterable{
		yield "I" => [1, 1.10];
		yield "II" => [2, 1.63];
		yield "III" => [3, 2.06];
	}

	#[DataProvider("burstLevels")]
	public function testWindBurstLaunchAndDirectionalImpulses(int $level, float $speed) : void{
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());
		$attacker = $this->createAttacker($world);
		$attacker->expects(self::once())->method("resetFallDistance");
		$attacker->expects(self::never())->method("setWindChargeFallProtection");
		$attacker->expects(self::once())->method("setMotion")->with(new Vector3(0.25, $speed, 0.0))->willReturn(true);

		$victim = self::createStub(MaceTestTarget::class);
		$victim->method("getPosition")->willReturn(new Position(0.5, 64.0, 0.5, $world));
		$victim->method("getBoundingBox")->willReturn(AxisAlignedBB::one());
		$victim->method("getWorld")->willReturn($world);

		$smashBystander = $this->createBystander($world, new Position(1.75, 64.0, 0.5, $world));
		$smashBystander->expects(self::once())->method("setMotion")->willReturnCallback(static function(Vector3 $motion) : bool{
			self::assertEqualsWithDelta(0.75, $motion->x, 0.00001);
			self::assertEqualsWithDelta(0.5216, $motion->y, 0.00001);
			return true;
		});
		$fringeBystander = $this->createBystander($world, new Position(3.25, 64.0, 0.5, $world));
		$fringeBystander->expects(self::once())->method("setMotion")->willReturnCallback(static function(Vector3 $motion) : bool{
			self::assertEqualsWithDelta(-0.15, $motion->x, 0.00001);
			self::assertEqualsWithDelta(0.5216, $motion->y, 0.00001);
			return true;
		});
		$gustBystander = $this->createBystander($world, new Position(3.75, 64.0, 0.5, $world));
		$gustBystander->expects(self::once())->method("setMotion")->willReturnCallback(static function(Vector3 $motion) use ($speed) : bool{
			self::assertEqualsWithDelta(0.06714 * $speed, $motion->x, 0.00001);
			self::assertLessThan(0, $motion->y);
			self::assertLessThan(0, $motion->z);
			return true;
		});
		$world->method("getNearbyEntities")->willReturnCallback(static fn(AxisAlignedBB $box, Entity $origin) : array =>
			$origin === $attacker ? [$gustBystander] : [$attacker, $smashBystander, $fringeBystander]
		);
		$world->expects(self::once())->method("addParticle")->willReturnCallback(static function(Vector3 $pos, \pocketmine\world\particle\Particle $particle) use ($attacker) : void{
			self::assertTrue($attacker->getPosition()->equals($pos));
			$packet = $particle->encode($pos)[0];
			self::assertInstanceOf(LevelEventPacket::class, $packet);
			self::assertSame(LevelEvent::PARTICLE_WIND_EXPLOSION, $packet->eventId);
		});
		$mace = VanillaItems::MACE();
		$mace->addEnchantment(new EnchantmentInstance(VanillaEnchantments::WIND_BURST(), $level));
		$mace->onSmash($attacker, $victim, 7.0);
	}

	private function createAttacker(World $world) : Player&MockObject{
		$player = self::createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$player->method("getPosition")->willReturn(new Position(0.5, 67.89044, 2.5, $world));
		$player->method("getWorld")->willReturn($world);
		$player->method("getMotion")->willReturn(new Vector3(0.25, -0.5, 0));
		return $player;
	}

	private function createBystander(World $world, Position $position) : MaceTestTarget&MockObject{
		$entity = self::createMock(MaceTestTarget::class);
		$entity->method("isAlive")->willReturn(true);
		$entity->method("getWorld")->willReturn($world);
		$entity->method("getPosition")->willReturn($position);
		$entity->method("getEyePos")->willReturn($position->add(0, 1.62, 0));
		$entity->method("getMotion")->willReturn(Vector3::zero());
		return $entity;
	}
}

abstract class MaceTestTarget extends Entity{
	public function __destruct(){}
}
