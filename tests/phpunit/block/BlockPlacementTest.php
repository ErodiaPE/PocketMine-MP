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

namespace pocketmine\block;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\CrafterOrientation;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\entity\Location;
use pocketmine\item\VanillaItems;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\PlayerStubTrait;
use pocketmine\world\BlockTransaction;
use pocketmine\world\World;
use function cos;
use function deg2rad;
use function sin;

/** The expected states were recorded on the official Bedrock 1.26.70 server. */
final class BlockPlacementTest extends TestCase{
	use PlayerStubTrait;

	private World $world;

	protected function setUp() : void{
		$this->world = self::createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturn(true);
		$this->world->method("getBlock")->willReturnCallback(fn(Vector3 $pos) => $this->blockAt((int) $pos->x, (int) $pos->y, (int) $pos->z));
		$this->world->method("getBlockAt")->willReturnCallback($this->blockAt(...));
	}

	/** A stone shell surrounds the air block at 0 64 0. */
	private function blockAt(int $x, int $y, int $z) : Block{
		$block = $x === 0 && $y === 64 && $z === 0 ? VanillaBlocks::AIR() : VanillaBlocks::STONE();
		$block->position($this->world, $x, $y, $z);
		return $block;
	}

	/** Places a block at 0 64 0. */
	private function place(Block $block, int $look, int $face = Facing::UP, float $feetY = 64, float $distance = 1.4, float $yawOffset = 0) : bool{
		$yaw = match($look){
			Facing::SOUTH => 0,
			Facing::WEST => 90,
			Facing::NORTH => 180,
			default => 270
		} + $yawOffset;
		$direction = new Vector3(-sin(deg2rad($yaw)), 0, cos(deg2rad($yaw)));
		$position = Vector3::zero()->getSide($look)->multiply(-$distance)->add(0.5, $feetY, 0.5);
		$player = self::createPlayerStub();
		$player->method("getHorizontalFacing")->willReturn($look);
		$player->method("getDirectionVector")->willReturn($direction);
		$player->method("getLocation")->willReturn(Location::fromObject($position, $this->world, $yaw, 0));
		$player->method("getPosition")->willReturn(Location::fromObject($position, $this->world));
		$player->method("getEyePos")->willReturn($position->add(0, 1.62, 0));

		$block->position($this->world, 0, 64, 0);
		$replace = $this->blockAt(0, 64, 0);
		return $block->place(new BlockTransaction($this->world), VanillaItems::AIR(), $replace, $replace->getSide(Facing::opposite($face)), $face, new Vector3(0.5, 0.5, 0.5), $player);
	}

	public function testVerticalOrientationDependsOnThePlayerPosition() : void{
		foreach([Facing::NORTH, Facing::SOUTH, Facing::WEST, Facing::EAST] as $look){
			$towardsPlayer = Facing::opposite($look);
			foreach([
				[64, 1.4, $towardsPlayer],
				[65, 1.4, Facing::UP],
				[61, 1.4, Facing::DOWN],
				[65, 3.0, $towardsPlayer] //too far away to be vertical
			] as [$feetY, $distance, $front]){
				foreach([VanillaBlocks::BARREL(), VanillaBlocks::DISPENSER(), VanillaBlocks::DROPPER(), VanillaBlocks::PISTON(), VanillaBlocks::STICKY_PISTON(), VanillaBlocks::JIGSAW()] as $block){
					self::assertTrue($this->place($block, $look, feetY: $feetY, distance: $distance));
					self::assertSame($front, $block->getFacing(), $block->getName());
				}
				$observer = VanillaBlocks::OBSERVER();
				$this->place($observer, $look, feetY: $feetY, distance: $distance);
				self::assertSame(Facing::opposite($front), $observer->getFacing());

				$crafter = VanillaBlocks::CRAFTER();
				$this->place($crafter, $look, feetY: $feetY, distance: $distance);
				self::assertSame(CrafterOrientation::fromFacings($front, $towardsPlayer), $crafter->getOrientation());
			}
		}
	}

	public function testJigsawRotation() : void{
		foreach([
			[Facing::SOUTH, 0, 0],
			[Facing::WEST, 1, 3],
			[Facing::NORTH, 2, 2],
			[Facing::EAST, 3, 1]
		] as [$look, $up, $down]){
			foreach([[65, $up], [61, $down], [64, 0]] as [$feetY, $rotation]){
				$jigsaw = VanillaBlocks::JIGSAW();
				$this->place($jigsaw, $look, feetY: $feetY);
				self::assertSame($rotation, $jigsaw->getRotation());
			}
		}
	}

	/** @return iterable<string, array{\Closure() : Block, bool}> */
	public static function horizontalBlocks() : iterable{
		yield "dried ghast" => [fn() => VanillaBlocks::DRIED_GHAST(), true];
		yield "fence gate" => [fn() => VanillaBlocks::OAK_FENCE_GATE(), true];
		yield "calibrated sculk sensor" => [fn() => VanillaBlocks::CALIBRATED_SCULK_SENSOR(), false];
	}

	/** @param \Closure() : Block $create */
	#[DataProvider("horizontalBlocks")]
	public function testHorizontalOrientation(\Closure $create, bool $towardsPlayer) : void{
		foreach([Facing::NORTH, Facing::SOUTH, Facing::WEST, Facing::EAST] as $look){
			$block = $create();
			self::assertTrue($this->place($block, $look));
			self::assertInstanceOf(HorizontalFacing::class, $block);
			self::assertSame($towardsPlayer ? Facing::opposite($look) : $look, $block->getFacing());
		}
	}

	public function testCeilingBellFacesThePlayer() : void{
		$bell = VanillaBlocks::BELL();
		self::assertTrue($this->place($bell, Facing::EAST, Facing::DOWN));
		self::assertSame(Facing::WEST, $bell->getFacing());
	}

	public function testWallHangingSignFacesTheSideThePlayerIsTurnedTo() : void{
		foreach([[-10, Facing::WEST], [10, Facing::EAST]] as [$offset, $expected]){
			$sign = VanillaBlocks::OAK_WALL_HANGING_SIGN();
			self::assertTrue($this->place($sign, Facing::SOUTH, Facing::NORTH, yawOffset: $offset));
			self::assertSame($expected, $sign->getFacing());
		}
	}

	public function testPlacedStates() : void{
		$quartz = VanillaBlocks::CHISELED_QUARTZ();
		$this->place($quartz, Facing::SOUTH, Facing::NORTH);
		self::assertSame(Axis::Y, $quartz->getAxis());

		$icicle = VanillaBlocks::ICICLE();
		$this->place($icicle, Facing::SOUTH);
		self::assertTrue($icicle->isAttached());

		$tripwire = VanillaBlocks::TRIPWIRE();
		$this->place($tripwire, Facing::SOUTH);
		self::assertTrue($tripwire->isSuspended());

		foreach([VanillaBlocks::SUSPICIOUS_SAND(), VanillaBlocks::SUSPICIOUS_GRAVEL()] as $block){
			$this->place($block, Facing::SOUTH);
			self::assertTrue($block->isHanging());
		}

		self::assertFalse($this->place(VanillaBlocks::VINES(), Facing::SOUTH, Facing::DOWN));
	}

	public function testEggsAndPicklesNeedSupportBelow() : void{
		foreach([VanillaBlocks::TURTLE_EGG(), VanillaBlocks::SEA_PICKLE()] as $block){
			self::assertTrue($block->canBePlacedAt($this->blockAt(0, 64, 0), Vector3::zero(), Facing::DOWN, false));
			$floating = VanillaBlocks::AIR();
			$floating->position($this->world, 0, 65, 0); //above the air block
			self::assertFalse($block->canBePlacedAt($floating, Vector3::zero(), Facing::DOWN, false));
		}
	}

	public function testPropertiesMatchBedrock() : void{
		//encouragement, flammability
		foreach([
			[VanillaBlocks::AZALEA(), 15, 100],
			[VanillaBlocks::AZALEA_LEAVES(), 15, 100],
			[VanillaBlocks::OAK_LEAVES(), 30, 60],
			[VanillaBlocks::BAMBOO(), 5, 20],
			[VanillaBlocks::BAMBOO_BLOCK(), 5, 20],
			[VanillaBlocks::OAK_LOG(), 5, 5],
			[VanillaBlocks::CRIMSON_STAIRS(), 0, 0],
			[VanillaBlocks::OAK_STAIRS(), 5, 20],
			[VanillaBlocks::MOSS_BLOCK(), 0, 0],
			[VanillaBlocks::PALE_MOSS_BLOCK(), 15, 100],
			[VanillaBlocks::BEE_NEST(), 5, 20],
			[VanillaBlocks::TARGET(), 0, 0]
		] as [$block, $encouragement, $flammability]){
			self::assertSame($encouragement, $block->getFlameEncouragement(), $block->getName());
			self::assertSame($flammability, $block->getFlammability(), $block->getName());
		}
		foreach([
			[VanillaBlocks::SOUL_TORCH(), 10],
			[VanillaBlocks::TORCH(), 14],
			[VanillaBlocks::ENCHANTING_TABLE(), 7],
			[VanillaBlocks::GLOWING_OBSIDIAN(), 13],
			[VanillaBlocks::ICE_CRYSTAL(), 4]
		] as [$block, $light]){
			self::assertSame($light, $block->getLightLevel(), $block->getName());
		}
		self::assertSame(0.8, VanillaBlocks::HONEY_BLOCK()->getFrictionFactor());
	}

	public function testDropsMatchBedrock() : void{
		$hand = VanillaItems::AIR();
		foreach([VanillaBlocks::CRAFTER(), VanillaBlocks::COPPER_GOLEM_STATUE(), VanillaBlocks::CHISELED_SOULSHALE(), VanillaBlocks::ICE_CRYSTAL()] as $block){
			self::assertCount(1, $block->getDrops($hand), $block->getName());
		}
		self::assertCount(0, VanillaBlocks::PACKED_ICE_BRICKS()->getDrops($hand));
		self::assertCount(1, VanillaBlocks::PACKED_ICE_BRICKS()->getDrops(VanillaItems::WOODEN_PICKAXE()));
		self::assertCount(0, VanillaBlocks::SNOW_BRICKS()->getDrops($hand));
		self::assertCount(1, VanillaBlocks::SNOW_BRICKS()->getDrops(VanillaItems::WOODEN_SHOVEL()));
	}
}
