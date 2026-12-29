<?php

declare(strict_types=1);

// Run only on explicit request, with the PHP runtime from the complete package.
function fail(string $reason) : never{
	fwrite(STDERR, $reason . PHP_EOL);
	exit(1);
}

function hasJava21(string $home) : bool{
	$jvm = PHP_OS_FAMILY === "Windows" ? "/bin/server/jvm.dll" : "/lib/server/libjvm.so";
	if(!is_file($home . $jvm) || !is_readable($home . "/release")){
		return false;
	}
	$release = (string) file_get_contents($home . "/release");
	return preg_match('/^JAVA_VERSION="21[."]/m', $release) === 1 && preg_match('/^OS_ARCH="(x86_64|amd64)"/mi', $release) === 1;
}

$windows = PHP_OS_FAMILY === "Windows";
$ini = realpath(dirname(__DIR__) . ($windows ? "/bin/php/php.ini" : "/bin/php7/bin/php.ini"));
$loaded = php_ini_loaded_file();
if($ini === false || $loaded === false || realpath($loaded) !== $ini || !extension_loaded("worldgen")){
	fail("Run the installer from a complete ErodiaPE server package with its bundled PHP and worldgen.");
}
$home = getenv("JAVA_HOME");
if($home === false || !is_file($home . ($windows ? "/bin/javac.exe" : "/bin/javac")) || !hasJava21($home)){
	fail("Set JAVA_HOME to a 64-bit JDK 21 installation before running this installer.");
}
$override = ini_get("worldgen.java_home");
if($override !== false && $override !== "" && !hasJava21($override)){
	fail("worldgen.java_home overrides JAVA_HOME. Correct it in $ini or remove that setting.");
}
$engine = str_replace("\\", "/", __DIR__) . "/terraform/build/engine";
$current = ini_get("worldgen.terraform_dir");
if($current !== "" && str_replace("\\", "/", (string) $current) !== $engine){
	fail("A different worldgen.terraform_dir is configured. Check $ini before installing.");
}
if(strpbrk($engine, "\r\n\"$") !== false || str_contains($engine, $windows ? ";" : ":")){
	fail("Move the server to a path without quotes, dollar signs, line breaks or Java classpath separators.");
}
echo "Installing TerraformGenerator and downloading its dependencies...", PHP_EOL;
$command = $windows ? ["cmd.exe", "/d", "/c", ".\\gradlew.bat", "installEngine"] : ["sh", "gradlew", "installEngine"];
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, __DIR__ . "/terraform");
if($process === false || proc_close($process) !== 0 || !is_file($engine . "/erodia-terraform.jar") || !is_file($engine . "/mappings.tsv") || !is_dir($engine . "/lib")){
	fail("TerraformGenerator installation failed. The PHP configuration was not changed.");
}
if($current === ""){
	$line = PHP_EOL . 'worldgen.terraform_dir="' . $engine . '"' . PHP_EOL;
	if(file_put_contents($ini, $line, FILE_APPEND | LOCK_EX) !== strlen($line)){
		fail("Set worldgen.terraform_dir manually in $ini to $engine");
	}
}
echo "TerraformGenerator installed at $engine. Keep JAVA_HOME set when starting the server.", PHP_EOL;
