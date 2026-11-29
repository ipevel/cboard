<?php

namespace Tests\P1;

use App\Protocols\ClashMeta;
use App\Protocols\Singbox\Singbox;
use App\Services\ServerService;
use App\Utils\Ech;
use App\Utils\Helper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

class EchExportTest extends DatabaseTestCase
{
    private $pair;

    protected function setUp(): void
    {
        parent::setUp();
        DB::getSchemaBuilder()->dropIfExists('v2_server_v2node');
        DB::getSchemaBuilder()->create('v2_server_v2node', function (Blueprint $t) {
            $t->increments('id');
            foreach (['name', 'host', 'port', 'network', 'protocol', 'flow'] as $field) $t->string($field)->nullable();
            foreach (['group_id', 'tags', 'tls_settings', 'network_settings', 'encryption_settings'] as $field) $t->text($field)->nullable();
            foreach (['server_port', 'tls', 'show', 'sort', 'parent_id', 'rate', 'created_at', 'updated_at'] as $field) $t->integer($field)->nullable();
        });
        $this->pair = Helper::generateEchKeyPair('public.example.test');
    }

    private function legacyConfig(): string
    {
        return base64_encode(substr(base64_decode($this->pair['ech_config']), 2));
    }

    private function node(array $tls = []): array
    {
        return [
            'name' => 'ECH node', 'host' => 'node.example.test', 'port' => '443', 'server_port' => '443',
            'protocol' => 'vmess', 'type' => 'vmess', 'network' => 'tcp', 'tls' => 1, 'flow' => '',
            'tls_settings' => array_merge([
                'server_name' => 'inner.example.test', 'ech' => 'custom',
                'ech_config' => $this->legacyConfig(), 'ech_key' => $this->pair['ech_key'],
                'private_key' => 'fixture-private-never-export', 'dns_env' => 'fixture-private-never-export',
            ], $tls),
            'network_settings' => [],
        ];
    }

    public function testLegacyBareEchConfigIsNormalizedToList(): void
    {
        $this->assertSame($this->pair['ech_config'], Ech::configList($this->legacyConfig()));
    }

    public function testPemEchConfigIsAccepted(): void
    {
        $pem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split($this->pair['ech_config'], 64, "\n")
            . "-----END ECH CONFIGS-----";
        $this->assertSame($this->pair['ech_config'], Ech::configList($pem));
    }

    public function testUriAndClashEncodingsStaySeparate(): void
    {
        $this->assertSame('cloudflare-ech.com+https://doh.pub/dns-query', Ech::uri(['ech' => 'cloudflare']));
        $this->assertNull(Ech::uri([]));
        $this->assertSame(
            ['enable' => true, 'config' => [$this->pair['ech_config']]],
            Ech::clash(['ech' => 'custom', 'ech_config' => $this->legacyConfig()])
        );
    }

    public function testStandardVmessUriCarriesEchAndTransportQuery(): void
    {
        $uri = Helper::buildVmessUri('11111111-1111-1111-1111-111111111111', $this->node(), true);
        $this->assertStringStartsWith('vmess://', $uri);
        $query = [];
        parse_str((string)parse_url(trim($uri), PHP_URL_QUERY), $query);
        $this->assertSame('tls', $query['security']);
        $this->assertSame($this->pair['ech_config'], $query['ech']);
    }

    public function testClashExportUsesNormalizedEchConfig(): void
    {
        $built = ClashMeta::buildVless('11111111-1111-1111-1111-111111111111', $this->node());
        $this->assertSame(['enable' => true, 'config' => [$this->pair['ech_config']]], $built['ech-opts']);
    }

    public function testSingboxDropsEmptyTransportAndKeepsEch(): void
    {
        $singbox = new Singbox(['uuid' => '11111111-1111-1111-1111-111111111111', 'id' => 1], []);
        $method = new \ReflectionMethod($singbox, 'buildVmess');
        $method->setAccessible(true);
        $outbound = $method->invoke($singbox, '11111111-1111-1111-1111-111111111111', $this->node());

        $this->assertArrayNotHasKey('transport', $outbound);
        $this->assertStringContainsString('BEGIN ECH CONFIGS', $outbound['tls']['ech']['config'][0]);
    }

    public function testHysteria2AndAnytlsUrisCarryEch(): void
    {
        foreach (['buildHysteria2Uri', 'buildAnytlsUri'] as $method) {
            $query = [];
            parse_str((string)parse_url(trim(Helper::$method('secret', $this->node())), PHP_URL_QUERY), $query);
            $this->assertSame($this->pair['ech_config'], $query['ech'], $method);
        }
    }

    public function testExportedPayloadsNeverCarryPrivateNodeFields(): void
    {
        $uuid = '11111111-1111-1111-1111-111111111111';
        $clash = json_encode(ClashMeta::buildVless($uuid, $this->node()));
        $this->assertStringNotContainsString('fixture-private-never-export', $clash);

        $singbox = new Singbox(['uuid' => $uuid, 'id' => 1], []);
        $method = new \ReflectionMethod($singbox, 'buildVmess');
        $method->setAccessible(true);
        $outbound = $method->invoke($singbox, $uuid, $this->node());
        $this->assertStringNotContainsString('fixture-private-never-export', json_encode($outbound));
    }

    public function testCloudflareEchKeepsExistingClientSyntaxAndSkipsNonTls(): void
    {
        $uuid = '11111111-1111-1111-1111-111111111111';
        $node = $this->node(['ech' => 'cloudflare']);
        $query = [];
        parse_str((string)parse_url(trim(Helper::buildVlessUri($uuid, $node)), PHP_URL_QUERY), $query);
        $this->assertSame('cloudflare-ech.com+https://doh.pub/dns-query', $query['ech']);
        $this->assertSame(
            ['enable' => true, 'query-server-name' => 'cloudflare-ech.com'],
            Ech::clash($node['tls_settings'])
        );

        $singbox = new Singbox(['uuid' => $uuid, 'id' => 1], []);
        $method = new \ReflectionMethod($singbox, 'buildVmess');
        $method->setAccessible(true);
        $this->assertSame(['enabled' => true], $method->invoke($singbox, $uuid, $node)['tls']['ech']);

        $plain = $node;
        $plain['tls'] = 0;
        $this->assertArrayNotHasKey('tls', $method->invoke($singbox, $uuid, $plain));
    }

    public function testV2nodeExposesLegacyVmessFieldAliasesWithoutPrivateKeys(): void
    {
        DB::table('v2_server_v2node')->insert([
            'name' => 'ECH node', 'host' => 'node.example.test', 'port' => '443', 'server_port' => 443,
            'protocol' => 'vmess', 'network' => 'tcp', 'tls' => 1, 'show' => 1, 'sort' => 1, 'rate' => 1,
            'group_id' => json_encode([1]),
            'tls_settings' => json_encode($this->node()['tls_settings']),
            'network_settings' => json_encode([]),
            'created_at' => time(), 'updated_at' => time(),
        ]);

        $available = (new ServerService())->getAvailableV2node($this->user(['group_id' => 1]));
        $this->assertCount(1, $available);
        $node = $available[0];
        $this->assertSame('inner.example.test', $node['tlsSettings']['serverName']);
        $this->assertSame(0, $node['tlsSettings']['allowInsecure']);
        $this->assertSame([], $node['networkSettings']);
        foreach (['private_key', 'ech_key', 'tls_key', 'dns_env'] as $private) {
            $this->assertArrayNotHasKey($private, $node['tlsSettings']);
            $this->assertArrayNotHasKey($private, $node['tls_settings']);
        }
    }
}