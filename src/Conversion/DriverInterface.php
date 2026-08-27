<?php

namespace PDEV\ImageOptimizer\Conversion;

interface DriverInterface {

	public function name(): string;

	public function supports( string $format ): bool;

	public function convert( string $source, string $destination, string $format, int $quality ): void;
}
