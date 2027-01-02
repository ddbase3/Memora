<?php declare(strict_types=1);

namespace Base3\Memora\Test\Service;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\CreateExtension\CreateMetadataCreateExtension;
use Base3\Memora\Extension\LoadMetadataExtension;
use Base3\Memora\Service\MetadataTypeCatalog;
use Base3\Memora\Service\MemoraMetadataService;
use Base3\Memora\UpdateExtension\UpdateMetadataUpdateExtension;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityMetadataType;
use Base3\ResourceFoundation\Dto\QueryResult;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use PHPUnit\Framework\TestCase;

final class MetadataTypeCatalogTest extends TestCase {

	private function type(string $name, array $schema): IEntityMetadataType {
		$type = $this->createStub(IEntityMetadataType::class);
		$type->method('getKey')->willReturn($name);
		$type->method('getSchema')->willReturn($schema);
		$type->method('getEditorSchema')->willReturn($schema + ['title' => 'Fixture']);
		$type->method('isApplicable')->willReturnCallback(fn($entry) => ($entry['type'] ?? '') === 'address' && in_array('location', $entry['tags'] ?? [], true));
		return $type;
	}

	private function catalog(array $types): MetadataTypeCatalog {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn($types);
		return new MetadataTypeCatalog($map);
	}

	public function testLargeIdentifierAndCombinedValuesRoundTripAndLegacyEncodingStaysUnchanged(): void {
		$types = $this->catalog([
			$this->type('meta_location_id', ['type' => 'string', 'pattern' => '^[1-9][0-9]*(?![\s\S])']),
			$this->type('combined', ['type' => 'object', 'required' => ['place','details'], 'properties' => [
				'place' => ['type' => 'string'], 'details' => ['type' => 'array','items' => ['type' => 'object']]
			]])
		]);
		$entry = ['type' => 'address', 'tags' => ['location']];
		$id = '922337203685477580812345';
		self::assertTrue($types->describe($entry)['meta_location_id']['applicable']);
		self::assertFalse($types->describe(['type' => 'address'])['meta_location_id']['applicable']);
		self::assertSame($id, $types->encode('meta_location_id', $id, $entry));
		self::assertSame($id, $types->decode('meta_location_id', $id));
		$structured = ['place'=>'Paris', 'details'=>[[]]];
		$json = $types->encode('combined', $structured, $entry);
		self::assertSame('{"place":"Paris","details":[{}]}', $json);
		self::assertSame($json, json_encode($types->decode('combined', $json)));
		self::assertSame('35', $types->encode('logo_offset_x', 35, []));
		self::assertSame('black', $types->encode('logo_color', 'black', []));
		self::assertFalse($types->isRegistered('logo_color'));
	}

	public function testDuplicateStorageKeyFailsClosed(): void {
		$catalog = $this->catalog([$this->type('same',['type'=>'string']),$this->type('same',['type'=>'string'])]);
		$this->expectException(\RuntimeException::class);
		$catalog->describe([]);
	}

	public function testNativeCreateAndUpdateUseSameValidationAndEffectiveTags(): void {
		$catalog = $this->catalog([$this->type('location_id',['type'=>'string','pattern'=>'^[0-9]+$'])]);
		$create = new CreateMetadataCreateExtension($catalog);
		$entry = ['type'=>'address','tags'=>['location'],'metadata'=>['location_id'=>'123456','logo_opacity'=>30]];
		$context = ['entry_id'=>42,'transaction_queries'=>[]];
		$create->beforeCreate($entry, $context);
		$create->create($entry,$context);
		self::assertSame('123456', $context['transaction_queries'][0]['values'][0]['data']);
		self::assertSame('30', $context['transaction_queries'][0]['values'][1]['data']);
		$query = $this->createStub(IMemoraQueryService::class);
		$query->method('executeQuery')->willReturn(new QueryResult([], []));
		$update = new UpdateMetadataUpdateExtension($query, $catalog);
		$ctx = ['entry_id'=>42,'current_entry'=>['type'=>'address','tags'=>[]],'transaction_queries'=>[]];
		$patch = ['addtags'=>['location'],'setmetadata'=>['location_id'=>'777']];
		$update->beforeUpdate($patch,$ctx);
		$update->update($patch,$ctx);
		self::assertSame('777', $ctx['transaction_queries'][0]['values'][0]['data']);
		$patch = ['removetags'=>['location'],'setmetadata'=>['location_id'=>'777']];
		$ctx['current_entry']['tags'] = ['location'];
		$this->expectException(\InvalidArgumentException::class);
		$update->beforeUpdate($patch,$ctx);
	}

	public function testInvalidTypeCannotBeWrittenThroughNativeCreate(): void {
		$catalog = $this->catalog([$this->type('location_id',['type'=>'string'])]);
		$create = new CreateMetadataCreateExtension($catalog);
		$entry = ['type'=>'address','tags'=>['location'],'metadata'=>['location_id'=>123]];
		$ctx = [];
		$this->expectException(\InvalidArgumentException::class);
		$create->beforeCreate($entry,$ctx);
	}

	public function testReadPathsPreserveTypedStringAndOldScalarsAndDenialPreventsQuery(): void {
		$catalog = $this->catalog([$this->type('location_id',['type'=>'string'])]);
		$query = $this->createMock(IMemoraQueryService::class);
		$query->expects(self::exactly(2))->method('executeQuery')->willReturn(new QueryResult([], [
			['entry_id'=>42,'name'=>'location_id','data'=>'922337203685477580812345'],
			['entry_id'=>42,'name'=>'logo_size','data'=>'10']
		]));
		$entries = $this->createStub(IEntityDataService::class);
		$entries->method('getEntry')->willReturn(['type'=>'address','tags'=>['location']]);
		$authorization = $this->createStub(IAuthorizationService::class);
		$authorization->method('decide')->willReturnOnConsecutiveCalls(AuthorizationDecision::allow(),AuthorizationDecision::allow(),AuthorizationDecision::deny());
		$service = new MemoraMetadataService($query,$entries,$catalog,$authorization);
		self::assertTrue($service->getMetadataTypes(42)['location_id']['applicable']);
		$expected = ['location_id'=>'922337203685477580812345','logo_size'=>10];
		self::assertSame($expected,$service->getMetadata(42));
		$load = new LoadMetadataExtension($query,$catalog);
		self::assertSame($expected,$load->processResult([['id'=>42]],['loadmetadata'=>true])[0]['metadata']);
		$this->expectException(AccessDeniedException::class);
		$service->getMetadata(42);
	}
}
