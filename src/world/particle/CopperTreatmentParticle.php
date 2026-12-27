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

namespace pocketmine\world\particle;

use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelEventPacket;

enum CopperTreatmentParticle : int implements Particle{
	// PHP 8.1 requires literal enum values. Keep these in sync with LevelEvent::COPPER_*.
	case WAX_ON = 2030;
	case WAX_OFF = 2031;
	case SCRAPE = 2032;

	public function encode(Vector3 $pos) : array{
		//Bedrock's copper treatment events play the sound together with the particles.
		return [LevelEventPacket::create($this->value, 0, $pos)];
	}
}
