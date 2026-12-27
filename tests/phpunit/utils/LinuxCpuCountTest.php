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

namespace pocketmine\utils;

use PHPUnit\Framework\TestCase;

final class LinuxCpuCountTest extends TestCase{

	public function testAffinityCountsInclusiveRangesAndSingletons() : void{
		$files = [
			"/proc/self/status" => "Pid:\t12\nCpus_allowed:\t00009c07\nCpus_allowed_list:\t0-2,10-12,15\n",
			"/proc/cpuinfo" => "processor : 0\n"
		];
		self::assertSame(7, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));
	}

	public function testUsesHostCountWhenAffinityIsUnavailable() : void{
		$files = [
			"/proc/self/status" => "Cpus_allowed_list:\t3-2\n",
			"/proc/cpuinfo" => "processor : 0\nprocessor\t: 1\nnot_a_processor : 2\n"
		];
		self::assertSame(2, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));
	}

	public function testFallsBackToPresentCpuListAndDefaultsToOne() : void{
		self::assertSame(4, LinuxCpuCount::detect(static fn(string $path) => match($path){
			"/proc/cpuinfo" => "model name: CPU\n",
			"/sys/devices/system/cpu/present" => "0-2,4\n",
			default => false
		}));
		self::assertSame(1, LinuxCpuCount::detect(static fn() => false));
	}

	public function testCgroupV2UsesLowestVisibleQuota() : void{
		$files = [
			"/proc/self/status" => "Cpus_allowed_list:\t0-7\n",
			"/proc/self/cgroup" => "0::/services/pocketmine/subgroup\n",
			"/proc/self/mountinfo" => "24 23 0:25 / /cg rw - cgroup2 cgroup rw\n",
			"/cg/cpu.max" => "max 100000\n",
			"/cg/services/cpu.max" => "250000 100000\n",
			"/cg/services/pocketmine/cpu.max" => "400000 100000\n",
			"/cg/services/pocketmine/subgroup/cpu.max" => "max 100000\n"
		];
		self::assertSame(2, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));

		$files["/cg/services/pocketmine/subgroup/cpu.max"] = "50000 100000\n";
		self::assertSame(1, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));

		$files["/proc/self/status"] = "Cpus_allowed_list:\t3\n";
		$files["/cg/services/pocketmine/subgroup/cpu.max"] = "max 100000\n";
		self::assertSame(1, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));
	}

	public function testCgroupNamespaceExposesQuotaAtRoot() : void{
		$files = [
			"/proc/self/status" => "Cpus_allowed_list:\t0-7\n",
			"/proc/self/cgroup" => "0::/\n",
			"/proc/self/mountinfo" => "24 23 0:25 /system/container /sys/fs/cgroup rw - cgroup2 cgroup rw\n",
			"/sys/fs/cgroup/cpu.max" => "200000 100000\n"
		];
		self::assertSame(2, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));
	}

	public function testCgroupV1LocatesCpuControllerWithMountedSubtree() : void{
		$files = [
			"/proc/self/status" => "Cpus_allowed_list:\t0-7\n",
			"/proc/self/cgroup" => "2:cpuacct,cpu:/services/pocketmine\n1:memory:/services/pocketmine\n0::/other\n",
			"/proc/self/mountinfo" => "25 20 0:25 /services /cg/with\\040space rw - cgroup cgroup rw,cpu,cpuacct\n" .
				"26 20 0:26 / /memory rw - cgroup cgroup rw,memory\n" .
				"27 20 0:27 / /unified rw - cgroup2 cgroup rw\n",
			"/cg/with space/cpu.cfs_quota_us" => "-1\n",
			"/cg/with space/cpu.cfs_period_us" => "100000\n",
			"/cg/with space/pocketmine/cpu.cfs_quota_us" => "300000\n",
			"/cg/with space/pocketmine/cpu.cfs_period_us" => "100000\n",
			"/memory/services/pocketmine/cpu.cfs_quota_us" => "100000\n",
			"/memory/services/pocketmine/cpu.cfs_period_us" => "100000\n",
			"/unified/other/cpu.max" => "200000 0\n"
		];
		self::assertSame(3, LinuxCpuCount::detect(static fn(string $path) => $files[$path] ?? false));
	}
}
