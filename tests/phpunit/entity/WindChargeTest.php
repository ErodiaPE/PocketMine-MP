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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\projectile\WindCharge;
use pocketmine\entity\projectile\WindChargeImpulse;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\world\particle\WindChargeBurstParticle;
use pocketmine\world\Position;
use pocketmine\world\sound\WindChargeBurstSound;
use pocketmine\world\World;

final class WindChargeTest extends TestCase{
	use \pocketmine\PlayerStubTrait;

	public function testOnlyDescentBelowLaunchHeightHurtsUntilReset() : void{
		$player = self::createPlayerStub();
		$location = new Location(0, 64, 0, null, 0, 0);
		(new \ReflectionProperty(Entity::class, "location"))->setValue($player, $location);
		(new \ReflectionProperty(Living::class, "effectManager"))->setValue($player, new effect\EffectManager($player));
		$damage = new \ReflectionMethod(\pocketmine\player\Player::class, "calculateFallDamage");
		(new \ReflectionMethod(\pocketmine\player\Player::class, "setWindChargeFallProtection"))->invoke($player, 64.0);
		self::assertLessThanOrEqual(0, $damage->invoke($player, 10.0));
		$location->y = 59.0;
		self::assertSame(2.0, $damage->invoke($player, 10.0));
		(new \ReflectionMethod(\pocketmine\player\Player::class, "resetFallDistance"))->invoke($player);
		self::assertSame(7.0, $damage->invoke($player, 10.0));
	}

	public function testItemConfigurationAndBedrockEffects() : void{
		$item = \pocketmine\item\VanillaItems::WIND_CHARGE();
		self::assertSame(64, $item->getMaxStackSize());
		self::assertSame(10, $item->getCooldownTicks());
		self::assertSame("wind_charge", $item->getCooldownTag());
		self::assertSame(EntityIds::WIND_CHARGE_PROJECTILE, WindCharge::getNetworkTypeId());
		$burst = (new WindChargeBurstParticle())->encode(Vector3::zero());
		self::assertInstanceOf(\pocketmine\network\mcpe\protocol\LevelEventPacket::class, $burst[0]);
		self::assertSame(LevelEvent::PARTICLE_WIND_EXPLOSION, $burst[0]->eventId);
		$sound = (new WindChargeBurstSound())->encode(Vector3::zero());
		self::assertInstanceOf(\pocketmine\network\mcpe\protocol\LevelSoundEventPacket::class, $sound[0]);
		self::assertSame(LevelSoundEvent::WIND_CHARGE_BURST, $sound[0]->sound);
	}

	public function testImpulseIsDirectionalAttenuatedAndBounded() : void{
		$origin = Vector3::zero();
		$near = WindChargeImpulse::calculate($origin, new Vector3(0, 0, 0), new Vector3(0, 1, 0));
		$far = WindChargeImpulse::calculate($origin, new Vector3(1, 0, 0), new Vector3(1, 1, 0));
		self::assertNotNull($near);
		self::assertNotNull($far);
		self::assertEqualsWithDelta(1.15, $near->y, 0.000001);
		self::assertGreaterThan(0, $far->x);
		self::assertLessThan($near->length(), $far->length());
		self::assertNull(WindChargeImpulse::calculate($origin, new Vector3(2, 0, 0), new Vector3(2, 1, 0)));
	}

	public function testBurstAddsMotionWithoutAreaDamage() : void{
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());
		$hit = new Vector3(0, 64, 0);
		$charge = WindChargeTestProjectile::create($world);
		$target = self::createMock(WindChargeTestTarget::class);
		$target->method("isAlive")->willReturn(true);
		$target->method("getPosition")->willReturn(new Position(0, 64, 0, $world));
		$target->method("getSize")->willReturn(new EntitySizeInfo(1.8, 0.6));
		$target->method("getMotion")->willReturn(new Vector3(0.25, 0, 0));
		$target->expects(self::never())->method("attack");
		$target->expects(self::once())->method("setMotion")->with(self::callback(static fn(Vector3 $motion) : bool => $motion->x === 0.25 && $motion->y > 1))->willReturn(false);
		$world->method("getNearbyEntities")->willReturn([$target]);
		$world->expects(self::once())->method("addSound")->with($hit, self::isInstanceOf(WindChargeBurstSound::class));
		$world->expects(self::once())->method("addParticle")->with($hit, self::isInstanceOf(WindChargeBurstParticle::class));
		$event = self::createStub(ProjectileHitEvent::class);
		$event->method("getRayTraceResult")->willReturn(new RayTraceResult(AxisAlignedBB::one(), Facing::UP, $hit));

		self::assertSame(1, $charge->getResultDamage());
		$charge->onHit($event);
	}
}

final class WindChargeTestProjectile extends WindCharge{

	public static function create(World $world) : self{
		$entity = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$entity->location = new Location(0, 64, 0, $world, 0, 0);
		$entity->motion = new Vector3(0, -1.5, 0);
		return $entity;
	}

	public function onHit(ProjectileHitEvent $event) : void{
		parent::onHit($event);
	}

	public function __destruct(){}
}

abstract class WindChargeTestTarget extends Entity{
	public function __destruct(){}
}
