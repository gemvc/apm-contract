<?php
namespace Gemvc\Core\Apm;

use Gemvc\Http\Request;
use Gemvc\Helper\ProjectHelper;

/**
 * Abstract APM Base Class - Shared implementation for all APM providers
 * 
 * This abstract class provides common functionality that all APM providers share:
 * - Request object management
 * - Common utility methods
 * - Request body extraction
 * - Configuration patterns
 * 
 * Provider-specific implementations must extend this class and implement
 * abstract methods for span creation, trace sending, etc.
 * 
 * @package Gemvc\Core\Apm
 */
abstract class AbstractApm implements ApmInterface
{
    /**
     * Request object for full request lifecycle tracking
     * 
     * @var Request|null
     */
    protected ?Request $request = null;

    /**
     * APM provider name from environment variable
     * 
     * @var string|null
     */
    protected ?string $apmName = null;

    /**
     * Whether APM is enabled
     * 
     * @var bool
     */
    protected bool $enabled = false;

    /**
     * Sample rate (0.0 to 1.0, where 1.0 = 100%)
     * 
     * @var float
     */
    protected float $sampleRate = 1.0;

    /**
     * Whether to trace response data
     * 
     * @var bool
     */
    protected bool $traceResponse = false;

    /**
     * Whether to trace database queries
     * 
     * @var bool
     */
    protected bool $traceDbQuery = false;

    /**
     * Whether to trace request body
     * 
     * @var bool
     */
    protected bool $traceRequestBody = false;

    /**
     * Current trace ID
     * 
     * @var string|null
     */
    protected ?string $traceId = null;

    /**
     * Root span for HTTP request (managed internally)
     * 
     * @var array<string, mixed>
     */
    protected array $rootSpan = [];

    /**
     * Whether this APM instance has already been flushed (for idempotent flush())
     * 
     * @var bool
     */
    protected bool $flushed = false;

    /**
     * Default maximum number of traces queued per provider batch
     */
    private const DEFAULT_MAX_BATCH_SIZE = 50;

    /**
     * Cached value of mt_getrandmax() for performance
     * 
     * @var float|null
     */
    private static ?float $cachedRandMax = null;

    /**
     * Cached result of Swoole/OpenSwoole runtime detection
     * 
     * @var bool|null
     */
    private static ?bool $isSwooleRuntime = null;

    /**
     * Cached result of short-lived HTTP SAPI detection (PHP-FPM, Apache, CGI, etc.)
     * 
     * @var bool|null
     */
    private static ?bool $isShortLivedSapi = null;

    /**
     * Stateless batch flushers registered per provider name for shutdown flushing.
     * Must NOT capture $this or Request instances.
     * 
     * @var array<string, array{endpoint: string, headers: array<string, string>, builder: callable(array<int, array<string, mixed>>): array<string, mixed>}>
     */
    private static array $batchFlushers = [];

    /**
     * Cached maximum batch size from APM_MAX_BATCH_SIZE
     * 
     * @var int|null
     */
    private static ?int $maxBatchSize = null;

    /**
     * Custom batch transport callback (overrides default AsyncApiCall transport)
     * Signature: function(string $endpoint, array $payload, array $headers): void
     * 
     * @var (callable(string, array<string, mixed>, array<string, string>): void)|null
     */
    private static $batchTransport = null;

    /**
     * Batched traces waiting to be sent
     * Structure: ['provider_name' => [trace1, trace2, ...]]
     * 
     * @var array<string, array<int, array<string, mixed>>>
     */
    private static array $batchedTraces = [];

    /**
     * Last batch send time (Unix timestamp)
     * 
     * @var float|null
     */
    private static ?float $lastBatchSendTime = null;

    /**
     * Batch send interval in seconds (default: 5)
     * Configurable via APM_SEND_INTERVAL environment variable
     * 
     * @var int|null
     */
    private static ?int $batchSendInterval = null;

    /**
     * Total traces sent per provider (for tracking/debugging)
     * 
     * @var array<string, int>
     */
    private static array $totalTracesSent = [];

    /**
     * Constructor - Initializes APM provider from environment variables
     * 
     * At runtime, instances are created with configuration loaded from environment variables.
     * The init() method is available for setup/configuration via CLI/GUI tools.
     * 
     * @param Request|null $request The HTTP request object
     * @param array<string, mixed> $config Optional configuration override
     */
    public function __construct(?Request $request = null, array $config = [])
    {
        $this->request = $request;

        // Set properties from config array (if provided) or environment variables
        // Config array takes precedence for runtime overrides
        $apmNameValue = $config['apm_name'] ?? $_ENV['APM_NAME'] ?? null;
        $this->apmName = is_string($apmNameValue) ? $apmNameValue : null;

        // Parse enabled flag (handle string 'true'/'false' or boolean)
        $enabledValue = $config['enabled'] ?? $_ENV['APM_ENABLED'] ?? 'true';
        $this->enabled = is_string($enabledValue) ? ($enabledValue === 'true' || $enabledValue === '1') : (bool) $enabledValue;

        // Parse sample rate (convert to float and clamp between 0.0 and 1.0)
        $sampleRateValue = $config['sample_rate'] ?? $_ENV['APM_SAMPLE_RATE'] ?? 1.0;
        $this->sampleRate = is_numeric($sampleRateValue) ? max(0.0, min(1.0, (float) $sampleRateValue)) : 1.0;

        // Parse boolean flags (handle string 'true'/'false' or boolean)
        $traceResponseValue = $config['trace_response'] ?? $_ENV['APM_TRACE_RESPONSE'] ?? false;
        $this->traceResponse = is_string($traceResponseValue) ? ($traceResponseValue === 'true' || $traceResponseValue === '1') : (bool) $traceResponseValue;

        $traceDbQueryValue = $config['trace_db_query'] ?? $_ENV['APM_TRACE_DB_QUERY'] ?? false;
        $this->traceDbQuery = is_string($traceDbQueryValue) ? ($traceDbQueryValue === 'true' || $traceDbQueryValue === '1') : (bool) $traceDbQueryValue;

        $traceRequestBodyValue = $config['trace_request_body'] ?? $_ENV['APM_TRACE_REQUEST_BODY'] ?? false;
        $this->traceRequestBody = is_string($traceRequestBodyValue) ? ($traceRequestBodyValue === 'true' || $traceRequestBodyValue === '1') : (bool) $traceRequestBodyValue;

        // Load provider-specific configuration from environment variables
        $this->loadConfiguration($config);

        // Store instance in Request object for sharing
        if ($this->request !== null) {
            $this->request->apm = $this;
        }

        // Automatically initialize root trace if Request is provided and tracing is enabled
        if ($this->request !== null && $this->isEnabled()) {
            $this->initializeRootTrace();
        }
    }

    /**
     * Destructor - Auto-flushes standalone APM instances (CLI/background jobs without Request)
     * that were not explicitly flushed, without using register_shutdown_function().
     */
    public function __destruct()
    {
        if ($this->request === null && !$this->flushed && $this->isEnabled()) {
            try {
                $this->flush();
            } catch (\Throwable $e) {
                if (ProjectHelper::isDevEnvironment()) {
                    error_log('APM: Destructor flush failed: ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * Force send all batched traces on shutdown (static method)
     * This should be called from shutdown handlers or server/worker shutdown events.
     * Uses stateless provider flushers registered via registerBatchFlusher() when available.
     * 
     * @return void
     */
    public static function forceSendAllBatches(): void
    {
        foreach (self::$batchedTraces as $providerName => $traces) {
            if (empty($traces)) {
                continue;
            }

            $flusher = self::$batchFlushers[$providerName] ?? null;
            if ($flusher !== null && $flusher['endpoint'] !== '') {
                try {
                    $batchPayload = ($flusher['builder'])($traces);
                    if (!empty($batchPayload)) {
                        self::dispatchBatchPayload($flusher['endpoint'], $batchPayload, $flusher['headers']);
                        self::$totalTracesSent[$providerName] = (self::$totalTracesSent[$providerName] ?? 0) + count($traces);
                        self::$lastBatchSendTime = microtime(true);
                    }
                } catch (\Throwable $e) {
                    error_log("APM: Failed to force-send batch on shutdown for {$providerName}: " . $e->getMessage());
                }
            } elseif (ProjectHelper::isDevEnvironment()) {
                error_log("APM: Warning - {$providerName} has " . count($traces) . " unsent traces on shutdown");
            }
        }

        // Clear batches on shutdown to prevent memory leaks
        self::$batchedTraces = [];
    }

    /**
     * Initialize APM provider with configuration (for setup/configuration via CLI/GUI)
     * 
     * This method is called during setup/configuration process (via CLI command or GUI)
     * to configure the provider. It loads provider-specific environment variables and
     * can be used to set up the .env file or configuration.
     * 
     * This is NOT called during runtime object creation - the constructor handles that.
     * 
     * @param array<string, mixed> $config Optional configuration override
     * @return bool True if initialization was successful, false otherwise
     */
    public function init(array $config = []): bool
    {
        try {
            // Load provider-specific configuration
            $this->loadConfiguration($config);

            // Store instance in Request object for sharing (if Request is available)
            if ($this->request !== null) {
                $this->request->apm = $this;
            }

            // Automatically initialize root trace if Request is provided and tracing is enabled
            if ($this->request !== null && $this->isEnabled()) {
                $this->initializeRootTrace();
            }

            return true;
        } catch (\Throwable $e) {
            // Log error in dev environment
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: Initialization failed: " . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * Load provider-specific configuration
     * 
     * Each provider must implement this to load its own configuration
     * from environment variables or config array.
     * 
     * @param array<string, mixed> $config Optional configuration override
     * @return void
     */
    abstract protected function loadConfiguration(array $config = []): void;

    /**
     * Initialize root trace from Request object
     * 
     * Each provider must implement this to start the root trace
     * with provider-specific span creation.
     * 
     * @return void
     */
    abstract protected function initializeRootTrace(): void;

    /**
     * Check if APM is enabled
     * 
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Check if response tracing is enabled
     * 
     * @return bool
     */
    public function shouldTraceResponse(): bool
    {
        return $this->traceResponse;
    }

    /**
     * Check if database query tracing is enabled
     * 
     * @return bool
     */
    public function shouldTraceDbQuery(): bool
    {
        return $this->traceDbQuery;
    }

    /**
     * Check if request body tracing is enabled
     * 
     * @return bool
     */
    public function shouldTraceRequestBody(): bool
    {
        return $this->traceRequestBody;
    }

    /**
     * Get current trace ID
     * 
     * @return string|null
     */
    public function getTraceId(): ?string
    {
        return $this->traceId;
    }

    /**
     * Check whether traces for this APM instance have already been flushed
     * 
     * @return bool
     */
    public function isFlushed(): bool
    {
        return $this->flushed;
    }

    /**
     * Get request body for tracing (reconstructs from parsed data)
     * 
     * Since php://input can only be read once and is already consumed,
     * we reconstruct the body from the parsed request data.
     * 
     * Always tries to format as JSON for better readability in traces,
     * falls back to URL-encoded format only if JSON encoding fails.
     * 
     * @return string|null The request body as string, or null if no body data
     */
    protected function getRequestBodyForTracing(): ?string
    {
        if ($this->request === null) {
            return null;
        }

        try {
            $method = $this->request->getMethod();

            // Get body data based on method
            $bodyData = null;
            if ($method === 'POST' && !empty($this->request->post)) {
                $bodyData = $this->request->post;
            } elseif ($method === 'PUT' && !empty($this->request->put)) {
                $bodyData = $this->request->put;
            } elseif ($method === 'PATCH' && !empty($this->request->patch)) {
                $bodyData = $this->request->patch;
            }

            if ($bodyData === null) {
                return null;
            }

            // Always try to format as JSON first (more readable in traces)
            $json = json_encode($bodyData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if ($json !== false) {
                return $json;
            }

            // Fallback to URL-encoded format if JSON encoding fails
            return http_build_query($bodyData);
        } catch (\Throwable $e) {
            // Silently fail - don't let request body tracing break the application
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: Failed to get request body for tracing: " . $e->getMessage());
            }
            return null;
        }
    }

    /**
     * Check if request should be sampled
     * 
     * @param bool $forceSample Force sampling (e.g., for errors) - always returns true if enabled
     * @return bool
     */
    protected function shouldSample(bool $forceSample = false): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        // Always sample errors regardless of sample rate
        if ($forceSample) {
            return true;
        }

        if ($this->sampleRate >= 1.0) {
            return true;
        }

        if ($this->sampleRate <= 0.0) {
            return false;
        }

        // Cache mt_getrandmax() result - it's a constant that never changes
        if (self::$cachedRandMax === null) {
            self::$cachedRandMax = (float) mt_getrandmax();
        }

        return (mt_rand() / self::$cachedRandMax) < $this->sampleRate;
    }

    /**
     * Parse boolean flag from config array or environment variable(s)
     * Handles both string ('true', '1', 'false', '0') and boolean values
     * 
     * @param array<string, mixed> $config Configuration array
     * @param string $configKey Config array key name
     * @param string $envKey Primary environment variable key
     * @param bool $default Default value if not found
     * @param string|null $envKey2 Optional secondary environment variable key (checked after primary)
     * @return bool Parsed boolean value
     */
    protected function parseBooleanFlag(array $config, string $configKey, string $envKey, bool $default = false, ?string $envKey2 = null): bool
    {
        $value = $config[$configKey]
            ?? $_ENV[$envKey]
            ?? ($envKey2 !== null ? ($_ENV[$envKey2] ?? null) : null)
            ?? $default;

        if (is_string($value)) {
            return $value === 'true' || $value === '1';
        }

        return (bool) $value;
    }

    /**
     * Parse sample rate from config array or environment variable
     * Clamps value between 0.0 and 1.0
     * 
     * @param array<string, mixed> $config Configuration array
     * @param string $envKey Environment variable key
     * @param float $default Default value
     * @return float Sample rate between 0.0 and 1.0
     */
    protected function parseSampleRate(array $config, string $envKey, float $default = 1.0): float
    {
        $sampleRate = $config['sample_rate'] ?? $_ENV[$envKey] ?? $default;

        if (!is_numeric($sampleRate)) {
            return $default;
        }

        $rate = (float) $sampleRate;
        return max(0.0, min(1.0, $rate));
    }

    /**
     * Determine span status from HTTP status code
     * 
     * @param int $statusCode HTTP status code
     * @return string STATUS_ERROR if >= 400, otherwise STATUS_OK
     */
    public static function determineStatusFromHttpCode(int $statusCode): string
    {
        return $statusCode >= 400 ? self::STATUS_ERROR : self::STATUS_OK;
    }

    /**
     * Limit string size for tracing (to avoid huge traces)
     * 
     * Truncates strings longer than the configured max length.
     * Max length is configurable via APM_MAX_STRING_LENGTH env var (default: 2000).
     * 
     * @param string $value The string to limit
     * @return string Limited string (max length from config)
     */
    public static function limitStringForTracing(string $value): string
    {
        // Get max length from environment variable (default: 2000)
        $maxLength = self::getMaxStringLength();

        if (strlen($value) > $maxLength) {
            // Truncate to maxLength - 3 to make room for '...'
            return substr($value, 0, $maxLength - 3) . '...';
        }
        return $value;
    }

    /**
     * Get maximum string length for tracing from environment variable
     * 
     * Reads APM_MAX_STRING_LENGTH from environment.
     * Returns default 2000 if not set or invalid.
     * 
     * @return int Maximum string length (default 2000)
     */
    private static function getMaxStringLength(): int
    {
        $envValue = $_ENV['APM_MAX_STRING_LENGTH'] ?? null;

        if ($envValue === null) {
            return 2000; // Default value
        }

        // Parse as integer, use default if not numeric
        return is_numeric($envValue) ? (int) $envValue : 2000;
    }

    /**
     * Get the Request object
     * 
     * @return Request|null
     */
    public function getRequest(): ?Request
    {
        return $this->request;
    }

    // ==========================================
    // Batching System (Time-based)
    // ==========================================

    /**
     * Set a custom transport callback for sending trace batches.
     * Pass null to restore the default AsyncApiCall fire-and-forget transport.
     * 
     * @param (callable(string, array<string, mixed>, array<string, string>): void)|null $transport
     * @return void
     */
    public static function setBatchTransport(?callable $transport): void
    {
        self::$batchTransport = $transport;
    }

    /**
     * Check if running in a Swoole/OpenSwoole runtime (cached per process)
     * 
     * @return bool
     */
    public static function isSwooleRuntime(): bool
    {
        if (self::$isSwooleRuntime === null) {
            self::$isSwooleRuntime = extension_loaded('openswoole') || extension_loaded('swoole');
        }

        return self::$isSwooleRuntime;
    }

    /**
     * Check if running in a short-lived HTTP SAPI (PHP-FPM, Apache, CGI, LiteSpeed, etc.)
     * where static memory is destroyed at the end of each request.
     *
     * @return bool
     */
    public static function isShortLivedSapi(): bool
    {
        if (self::$isShortLivedSapi === null) {
            self::$isShortLivedSapi = in_array(
                PHP_SAPI,
                ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'apache2filter', 'litespeed', 'cli-server', 'embed'],
                true
            );
        }

        return self::$isShortLivedSapi;
    }

    /**
     * Register a stateless batch flusher for this provider so forceSendAllBatches()
     * can transmit remaining queued traces on worker/process shutdown without retaining $this.
     *
     * @param string $endpoint API endpoint URL
     * @param array<string, string> $headers HTTP headers
     * @param callable(array<int, array<string, mixed>>): array<string, mixed> $payloadBuilder Stateless payload builder
     * @return void
     */
    protected function registerBatchFlusher(string $endpoint, array $headers, callable $payloadBuilder): void
    {
        $providerName = $this->apmName ?? 'unknown';
        self::$batchFlushers[$providerName] = [
            'endpoint' => $endpoint,
            'headers' => $headers,
            'builder' => $payloadBuilder,
        ];
    }

    /**
     * Get maximum batch size from APM_MAX_BATCH_SIZE environment variable.
     * Default: 50, minimum: 1. Cached statically per process.
     * 
     * @return int Maximum number of traces queued per provider batch
     */
    private static function getMaxBatchSize(): int
    {
        if (self::$maxBatchSize !== null) {
            return self::$maxBatchSize;
        }

        $envValue = self::DEFAULT_MAX_BATCH_SIZE;
        if (isset($_ENV['APM_MAX_BATCH_SIZE']) && is_numeric($_ENV['APM_MAX_BATCH_SIZE'])) {
            $envValue = (int) $_ENV['APM_MAX_BATCH_SIZE'];
        }

        self::$maxBatchSize = max(1, $envValue);

        return self::$maxBatchSize;
    }

    /**
     * Get batch send interval from environment variable
     * Default: 5 seconds
     * 
     * Uses static caching to avoid re-parsing the environment variable on every call.
     * 
     * @return int Interval in seconds
     */
    private static function getBatchSendInterval(): int
    {
        // Use cached value if already parsed
        if (self::$batchSendInterval !== null) {
            return self::$batchSendInterval;
        }

        // Parse environment variable once and cache the result
        $envValue = 5; 
        if (isset($_ENV['APM_SEND_INTERVAL']) && is_numeric($_ENV['APM_SEND_INTERVAL'])) {
            $envValue = (int) $_ENV['APM_SEND_INTERVAL']; 
        }
        
        // Cache the parsed value (minimum 1 second)
        self::$batchSendInterval = max(1, $envValue);
        
        return self::$batchSendInterval;
    }

    /**
     * Add trace to batch for later sending
     * 
     * @param array<string, mixed> $tracePayload Provider-specific trace payload
     * @return void
     */
    protected function addTraceToBatch(array $tracePayload): void
    {
        if (empty($tracePayload)) {
            return;
        }

        $providerName = $this->apmName ?? 'unknown';

        // Initialize batch for this provider if needed
        if (!isset(self::$batchedTraces[$providerName])) {
            self::$batchedTraces[$providerName] = [];
        }

        // Enforce batch size cap across all runtimes (Swoole, FPM, Apache, CLI) to prevent unbounded memory growth
        $maxBatchSize = self::getMaxBatchSize();

        if (count(self::$batchedTraces[$providerName]) >= $maxBatchSize) {
            // Drop oldest trace to make room (FIFO)
            array_shift(self::$batchedTraces[$providerName]);
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: Batch size limit reached ({$maxBatchSize}) for {$providerName} - dropping oldest trace");
            }
        }

        // Add trace to batch
        self::$batchedTraces[$providerName][] = $tracePayload;

        // Initialize last send time if not set
        if (self::$lastBatchSendTime === null) {
            self::$lastBatchSendTime = microtime(true);
        }
    }

    /**
     * Check if batch should be sent (time-based)
     * 
     * @return bool True if batch should be sent
     */
    protected function shouldSendBatch(): bool
    {
        if (empty(self::$batchedTraces)) {
            return false;
        }

        // If last send time not set, set it now
        if (self::$lastBatchSendTime === null) {
            self::$lastBatchSendTime = microtime(true);
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: First batch - setting initial send time, will send after interval");
            }
            return false;
        }

        $interval = self::getBatchSendInterval();
        $elapsed = microtime(true) - self::$lastBatchSendTime;
        $shouldSend = $elapsed >= $interval;

        if (ProjectHelper::isDevEnvironment() && $shouldSend) {
            $providerName = $this->apmName ?? 'unknown';
            $traces = self::$batchedTraces[$providerName] ?? [];
            error_log("APM: shouldSendBatch = true - {$providerName} has " . count($traces) . " traces, elapsed: " . round($elapsed, 2) . "s (interval: {$interval}s)");
        }

        return $shouldSend;
    }

    /**
     * Send batch if needed (time-based check)
     * This should be called periodically (e.g., after each flush)
     * 
     * @return void
     */
    protected function sendBatchIfNeeded(): void
    {
        // In Swoole: skip all batch operations to avoid any overhead
        // We rely on the explicit flush() called by OpenSwooleServer at the end of the request
        if (self::isSwooleRuntime()) {
            // In Swoole: Skip all batch operations (checking and sending)
            // This prevents any overhead and connection pool issues
            // Batches will accumulate (with size limit) but won't be sent until flush()
            return;
        }

        // In short-lived HTTP SAPIs (PHP-FPM, Apache, CGI, etc.), static memory is destroyed
        // at the end of each request — waiting for APM_SEND_INTERVAL would drop 100% of traces.
        if (self::isShortLivedSapi()) {
            $this->sendBatch();
            return;
        }

        if (!$this->shouldSendBatch()) {
            // Log in dev environment to help debug batching
            if (ProjectHelper::isDevEnvironment()) {
                $providerName = $this->apmName ?? 'unknown';
                $traces = self::$batchedTraces[$providerName] ?? [];
                if (!empty($traces)) {
                    $elapsed = self::$lastBatchSendTime !== null
                        ? microtime(true) - self::$lastBatchSendTime
                        : 0;
                    $interval = self::getBatchSendInterval();
                    $remaining = max(0, $interval - $elapsed);
                    error_log("APM: Batch not sent yet - {$providerName} has " . count($traces) . " traces queued, " . round($remaining, 2) . "s until next send");
                }
            }
            return;
        }

        // Log that we're about to send
        if (ProjectHelper::isDevEnvironment()) {
            $providerName = $this->apmName ?? 'unknown';
            $traces = self::$batchedTraces[$providerName] ?? [];
            error_log("APM: Sending batch now - {$providerName} has " . count($traces) . " traces to send");
        }

        $this->sendBatch();
    }

    /**
     * Send all batched traces for this provider
     * 
     * @return void
     */
    protected function sendBatch(): void
    {
        $providerName = $this->apmName ?? 'unknown';

        // Get traces for this provider
        $traces = self::$batchedTraces[$providerName] ?? [];

        if (empty($traces)) {
            return;
        }

        try {
            // Build batch payload (provider-specific)
            $batchPayload = $this->buildBatchPayload($traces);

            if (empty($batchPayload)) {
                // Clear batch even if payload is empty
                self::$batchedTraces[$providerName] = [];
                self::$lastBatchSendTime = microtime(true);
                return;
            }

            // Get endpoint and headers (provider-specific)
            $endpoint = $this->getBatchEndpoint();
            $headers = $this->getBatchHeaders();

            if (empty($endpoint)) {
                error_log("APM: Cannot send batch - endpoint not configured for provider: {$providerName}");
                self::$batchedTraces[$providerName] = [];
                self::$lastBatchSendTime = microtime(true);
                return;
            }

            // Send batch using AsyncApiCall (fire-and-forget)
            $this->sendBatchAsync($endpoint, $batchPayload, $headers);

            // Clear batch after successful send
            $traceCount = count($traces);

            // Track total traces sent per provider
            self::$totalTracesSent[$providerName] = (self::$totalTracesSent[$providerName] ?? 0) + $traceCount;
            $totalSent = self::$totalTracesSent[$providerName];

            self::$batchedTraces[$providerName] = [];
            self::$lastBatchSendTime = microtime(true);

            // Always log successful sends to track trace counts
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: Batch sent successfully - Provider: {$providerName}, Traces in batch: {$traceCount}, Total sent: {$totalSent}");
            }
        } catch (\Throwable $e) {
            // Log error but don't clear batch (will retry on next interval)
            error_log("APM: Failed to send batch for provider {$providerName}: " . $e->getMessage());
        }
    }

    /**
     * Send batch via AsyncApiCall (Fire-and-Forget) or custom transport.
     * Exceptions propagate to sendBatch() so failed batches are retained for retry.
     * 
     * @param string $endpoint API endpoint URL
     * @param array<string, mixed> $payload Batch payload
     * @param array<string, string> $headers HTTP headers
     * @return void
     */
    private function sendBatchAsync(string $endpoint, array $payload, array $headers): void
    {
        self::dispatchBatchPayload($endpoint, $payload, $headers);
    }

    /**
     * Dispatch a batch payload via custom transport or AsyncApiCall (fire-and-forget).
     *
     * @param string $endpoint API endpoint URL
     * @param array<string, mixed> $payload Batch payload
     * @param array<string, string> $headers HTTP headers
     * @return void
     */
    private static function dispatchBatchPayload(string $endpoint, array $payload, array $headers): void
    {
        if (self::$batchTransport !== null) {
            (self::$batchTransport)($endpoint, $payload, $headers);
            return;
        }

        $async = new \Gemvc\Http\AsyncApiCall();

        // Set timeouts (5s connect, 10s total) - keeps it short for APM
        $async->setTimeouts(5, 10);

        // Add POST request with automatic JSON encoding
        // The header 'Content-Type: application/json' is automatically handled by addPost
        $async->addPost('apm_batch_send', $endpoint, $payload, $headers);

        // Fire and forget - executes in background without blocking
        $async->fireAndForget();

        // Log successful initiation in dev environment
        if (ProjectHelper::isDevEnvironment()) {
            error_log("APM: Async batch sending initiated for " . count($payload) . " traces");
        }
    }

    /**
     * Force send batch immediately (for shutdown/flush scenarios)
     * 
     * @return void
     */
    protected function forceSendBatch(): void
    {
        $providerName = $this->apmName ?? 'unknown';
        $traces = self::$batchedTraces[$providerName] ?? [];

        if (empty($traces)) {
            if (ProjectHelper::isDevEnvironment()) {
                error_log("APM: forceSendBatch called but no traces queued for {$providerName}");
            }
            return;
        }

        if (ProjectHelper::isDevEnvironment()) {
            error_log("APM: forceSendBatch - forcing immediate send for {$providerName} with " . count($traces) . " traces");
        }

        $this->sendBatch();
    }

    /**
     * Build batch payload from multiple traces
     * Each provider must implement this to combine multiple traces into a single payload
     * 
     * @param array<int, array<string, mixed>> $traces Array of trace payloads
     * @return array<string, mixed> Combined batch payload
     */
    abstract protected function buildBatchPayload(array $traces): array;

    /**
     * Get endpoint URL for batch sending
     * Each provider must implement this to return its API endpoint
     * 
     * @return string API endpoint URL
     */
    abstract protected function getBatchEndpoint(): string;

    /**
     * Get HTTP headers for batch sending (e.g., API key)
     * Each provider must implement this to return required headers
     * 
     * @return array<string, string> HTTP headers as key-value pairs
     */
    abstract protected function getBatchHeaders(): array;
}