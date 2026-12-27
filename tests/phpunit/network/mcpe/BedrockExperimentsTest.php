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
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\handler\ResourcePacksPacketHandler;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use pocketmine\utils\Utils;

final class BedrockExperimentsTest extends TestCase{

	private const COMPANION = "data_driven_vanilla_blocks_and_items";

	private function experiments(mixed $settings, int $expectedWarnings = 0) : BedrockExperiments{
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::exactly($expectedWarnings))->method("warning");
		return new BedrockExperiments($settings, $logger);
	}

	/**
	 * @phpstan-return \Generator<string, array{array<string, bool>, array<string, bool>}, void, void>
	 */
	public static function validSettingsProvider() : \Generator{
		yield "empty" => [[], []];
		yield "all disabled" => [["offhand_parity" => false, "first_flag" => false], []];
		yield "generic flags" => [
			["first_flag" => true, "second_flag_2" => true, "disabled_flag" => false],
			["first_flag" => true, "second_flag_2" => true]
		];
		yield "creator features without off-hand parity" => [
			["upcoming_creator_features" => true, "experimental_creator_cameras" => true, "voxel_shapes" => true, "offhand_parity" => false],
			["upcoming_creator_features" => true, "experimental_creator_cameras" => true, "voxel_shapes" => true]
		];
		yield "offhand parity adds companion" => [
			["offhand_parity" => true],
			["offhand_parity" => true, self::COMPANION => true]
		];
		yield "offhand parity overrides disabled companion" => [
			[self::COMPANION => false, "offhand_parity" => true],
			["offhand_parity" => true, self::COMPANION => true]
		];
		yield "companion alone" => [[self::COMPANION => true], [self::COMPANION => true]];
	}

	/**
	 * @dataProvider validSettingsProvider
	 *
	 * @param bool[] $settings
	 * @param bool[] $expected
	 * @phpstan-param array<string, bool> $settings
	 * @phpstan-param array<string, bool> $expected
	 */
	public function testValidSettings(array $settings, array $expected) : void{
		$experiments = $this->experiments($settings);

		self::assertSame($expected, $experiments->toNetwork()->getExperiments());
		self::assertSame($expected !== [], $experiments->toNetwork()->hasPreviouslyUsedExperiments());
		foreach(Utils::stringifyKeys($settings) as $id => $value){
			self::assertSame(isset($expected[$id]), $experiments->isEnabled($id));
		}
		self::assertFalse($experiments->isEnabled("absent_flag"));
	}

	/**
	 * @phpstan-return \Generator<string, array{mixed}, void, void>
	 */
	public static function invalidSettingsProvider() : \Generator{
		yield "not a mapping" => ["offhand_parity"];
		yield "null" => [null];
		yield "boolean" => [true];
		yield "string false" => [["offhand_parity" => "false"]];
		yield "string true" => [["offhand_parity" => "true"]];
		yield "integer value" => [["offhand_parity" => 1]];
		yield "null value" => [["offhand_parity" => null]];
		yield "integer key" => [[true]];
		yield "empty ID" => [["" => true]];
		yield "uppercase ID" => [["Offhand_parity" => true]];
		yield "leading digit" => [["1flag" => true]];
		yield "trailing newline" => [["flag\n" => true]];
	}

	/**
	 * @dataProvider invalidSettingsProvider
	 */
	public function testInvalidSettingsAreRejectedWithWarning(mixed $settings) : void{
		$experiments = $this->experiments($settings, 1);

		self::assertSame([], $experiments->toNetwork()->getExperiments());
		self::assertFalse($experiments->toNetwork()->hasPreviouslyUsedExperiments());
		self::assertFalse($experiments->isEnabled(BedrockExperiments::OFFHAND_PARITY));
		self::assertFalse($experiments->isEnabled(self::COMPANION));
	}

	public function testInvalidEntryDoesNotDiscardValidOnes() : void{
		$experiments = $this->experiments(["bad_flag" => "false", "good_flag" => true], 1);

		self::assertSame(["good_flag" => true], $experiments->toNetwork()->getExperiments());
	}

	public function testResourcePackStackCarriesExperiments() : void{
		$experiments = $this->experiments(["offhand_parity" => true, "voxel_shapes" => true, "experimental_creator_cameras" => false]);

		/** @var ResourcePackStackPacket[] $sent */
		$sent = [];
		$session = $this->createMock(NetworkSession::class);
		$session->method("getExperiments")->willReturn($experiments);
		$session->method("getLogger")->willReturn(self::createStub(\Logger::class));
		$session->expects(self::once())->method("sendDataPacket")->willReturnCallback(
			function(ResourcePackStackPacket $packet) use (&$sent) : bool{
				$sent[] = $packet;
				return true;
			}
		);

		$handler = new ResourcePacksPacketHandler($session, [], [], false, false, function() : void{});
		self::assertTrue($handler->handleResourcePackClientResponse(
			ResourcePackClientResponsePacket::create(ResourcePackClientResponseStatus::HAVE_ALL_PACKS, [])
		));
		self::assertCount(1, $sent);

		$writer = new ByteBufferWriter();
		$sent[0]->encode($writer);
		$decoded = new ResourcePackStackPacket();
		$reader = new ByteBufferReader($writer->getData());
		$decoded->decode($reader);

		self::assertSame(0, $reader->getUnreadLength());
		self::assertSame(
			["offhand_parity" => true, "voxel_shapes" => true, self::COMPANION => true],
			$decoded->experiments->getExperiments()
		);
		self::assertTrue($decoded->experiments->hasPreviouslyUsedExperiments());
	}
}
