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

namespace pocketmine\world\generator\noise;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use pocketmine\utils\Random;
use function fastnoise_simplex3d;
use function implode;
use function serialize;

#[RequiresPhpExtension('fastnoise')]
final class NativeSimplexTest extends TestCase{

	/**
	 * Any difference, even in the last bit, could create cliffs at the border of chunks which already exist.
	 */
	public function testSameAsPhp() : void{
		$random = new Random(12345);
		for($i = 0; $i < 150; ++$i){
			$seed = $random->nextInt();
			$octaves = $random->nextRange(1, 6);
			$persistence = [1 / 4, 1 / 2, 0.3][$i % 3];
			$expansion = [1 / 32, 1 / 64, 0.017][$i % 3];
			//subclasses always use the PHP version
			$php = new class(new Random($seed), $octaves, $persistence, $expansion) extends Simplex{};
			$native = new Simplex(new Random($seed), $octaves, $persistence, $expansion);

			$range = $i % 5 === 0 ? 30_000_000 : 5_000;
			$args = [
				16, $random->nextBoundedInt(9) * 8, 16,
				[4, 2, 16][$i % 3], [8, 4, 1][$i % 3], [4, 8, 1][$i % 3],
				$random->nextRange(-$range, $range) * 16, $random->nextRange(-8, 32) * 8, $random->nextRange(-$range, $range) * 16
			];
			//serialize() keeps the exact value and type of every number
			self::assertTrue(serialize($php->getFastNoise3D(...$args)) === serialize($native->getFastNoise3D(...$args)), "Different noise for seed $seed and arguments " . implode(", ", $args));
		}
	}

	public function testInvalidPermutations() : void{
		$this->expectException(\ValueError::class);
		fastnoise_simplex3d([1, 2, 3], 0, 0, 0, 1, 1, 1, 16, 16, 16, 4, 4, 4, 0, 0, 0);
	}
}
