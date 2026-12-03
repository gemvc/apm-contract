<?php

namespace Gemvc\Core\Apm;

use Gemvc\Http\Request;

/**
 * APM Factory - Universal factory for APM provider instances
 * 
 * Universal factory that dynamically instantiates any APM provider based on
 * the APM_NAME environment variable. Follows Open/Closed Principle - new providers
 * can be added without modifying this factory.
 * 
 * Works like UniversalQueryExecuter for databases - provides a universal abstraction
 * layer that hides implementation details. The core framework uses ApmFactory::create()
 * without knowing which provider is installed.
 * 
 * Provider naming convention (standardized through init() process):
 * - APM_NAME="TraceKit" -> Gemvc\Core\Apm\Providers\TraceKit\TraceKitProvider
 * - APM_NAME="Datadog" -> Gemvc\Core\Apm\Providers\Datadog\DatadogProvider
 * - APM_NAME="NewRelic" -> Gemvc\Core\Apm\Providers\NewRelic\NewRelicProvider
 * 
 * Provider names are standardized by senior developers through the init() process.
 * Auto-discovers installed APM provider packages. No registration needed!
 * 
 * @package Gemvc\Core\Apm
 */
class ApmFactory
{
    /**
     * Custom factory callback override (useful for testing or custom instantiation)
     *
     * @var (callable(?Request, array<string, mixed>): ?ApmInterface)|null
     */
    private static $customFactory = null;

    /**
     * Whether isEnabled() lookup has been cached
     *
     * @var bool
     */
    private static bool $isEnabledCached = false;

    /**
     * Cached result of isEnabled()
     *
     * @var string|null
     */
    private static ?string $cachedProviderName = null;

    /**
     * Cached provider class lookup (providerName => FQCN or null if not installed)
     *
     * @var array<string, class-string<ApmInterface>|null>
     */
    private static array $resolvedClassCache = [];

    /**
     * Register a custom factory callback for creating APM instances.
     * Pass null to restore the default provider auto-discovery behavior.
     *
     * @param (callable(?Request, array<string, mixed>): ?ApmInterface)|null $factory
     * @return void
     */
    public static function setCustomFactory(?callable $factory): void
    {
        self::$customFactory = $factory;
    }

    /**
     * Reset all static lookup caches and any custom factory override.
     * Primarily intended for tests or when APM environment variables change at runtime.
     *
     * @return void
     */
    public static function resetCache(): void
    {
        self::$isEnabledCached = false;
        self::$cachedProviderName = null;
        self::$resolvedClassCache = [];
        self::$customFactory = null;
    }

    /**
     * Create APM instance based on APM_NAME environment variable
     * 
     * Universal factory method that dynamically instantiates any APM provider
     * based on the APM_NAME environment variable. Follows Open/Closed Principle -
     * new providers can be added without modifying this factory.
     * 
     * Provider naming convention (standardized through init() process):
     * - APM_NAME="TraceKit" -> Gemvc\Core\Apm\Providers\TraceKit\TraceKitProvider
     * - APM_NAME="Datadog" -> Gemvc\Core\Apm\Providers\Datadog\DatadogProvider
     * 
     * Creates the provider instance which automatically loads configuration from
     * environment variables. The init() method is for setup/configuration via CLI/GUI,
     * not for runtime object creation.
     * 
     * @param Request|null $request The HTTP request object
     * @param array<string, mixed> $config Optional configuration override
     * @return ApmInterface|null APM instance or null if disabled/not configured/not found
     */
    public static function create(?Request $request = null, array $config = []): ?ApmInterface
    {
        if (self::$customFactory !== null) {
            return (self::$customFactory)($request, $config);
        }

        $providerName = self::isEnabled();
        if ($providerName === null) {
            return null;
        }

        if (!array_key_exists($providerName, self::$resolvedClassCache)) {
            // Use provider name directly (init command sets standardized name)
            $className = "Gemvc\\Core\\Apm\\Providers\\{$providerName}\\{$providerName}Provider";

            // Check if provider package is installed (class_exists triggers autoloading)
            if (!class_exists($className, true) || !is_subclass_of($className, ApmInterface::class)) {
                if (self::isDevEnvironment()) {
                    error_log("APM: Provider '{$providerName}' package not installed. Install with: composer require gemvc/apm-" . strtolower($providerName));
                }
                self::$resolvedClassCache[$providerName] = null;
                return null;
            }

            self::$resolvedClassCache[$providerName] = $className;
        }

        $resolvedClass = self::$resolvedClassCache[$providerName];
        if ($resolvedClass === null) {
            return null;
        }

        return new $resolvedClass($request, $config);
    }

    public static function isEnabled(): ?string
    {
        if (self::$isEnabledCached) {
            return self::$cachedProviderName;
        }

        self::$isEnabledCached = true;
        $apmName = $_ENV['APM_NAME'] ?? null;
        if (!is_string($apmName) || $apmName === '') {
            self::$cachedProviderName = null;
            return null;
        }
        $enabled = $_ENV['APM_ENABLED'] ?? 'true';
        // Accept 'true', '1', or boolean true (consistent with AbstractApm)
        $isEnabled = is_string($enabled) ? ($enabled === 'true' || $enabled === '1') : (bool)$enabled;
        if (!$isEnabled) {
            self::$cachedProviderName = null;
            return null;
        }
        // Return as-is (init command sets it correctly)
        self::$cachedProviderName = $apmName;
        return self::$cachedProviderName;
    }

    /**
     * Check if running in development environment
     * 
     * @return bool
     */
    private static function isDevEnvironment(): bool
    {
        return ($_ENV['APP_ENV'] ?? '') === 'dev';
    }
}
