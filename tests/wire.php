<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use Aws\S3\S3Client;
use Componenta\Filesystem\S3\{S3Config,S3Filesystem};
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

function checkWire(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function listing(string $prefix, string $content = '', int $limit = 1, bool $delimiter = false): Response {
    $count = substr_count($content, '<Contents>') + substr_count($content, '<CommonPrefixes>');
    return new Response(200,['Content-Type'=>'application/xml'],
        '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        .'<Name>test-bucket</Name><Prefix>'.$prefix.'</Prefix><EncodingType>url</EncodingType><MaxKeys>'.$limit.'</MaxKeys>'
        .($delimiter ? '<Delimiter>%2F</Delimiter>' : '')
        .'<KeyCount>'.$count.'</KeyCount><IsTruncated>false</IsTruncated>'.$content.'</ListBucketResult>');
}
// Mock below the SDK parser/serializer, not at the Result level. No network is used.
$crc = base64_encode(hash('crc32b','abc',true));
$responses = [
    listing('', '<Contents><Key>x%252Fy</Key><Size>3</Size><ETag>"test"</ETag><LastModified>2026-01-01T00:00:00Z</LastModified><StorageClass>STANDARD</StorageClass></Contents>', 1000, true),
    new Response(200,['Content-Length'=>'3','ETag'=>'"test"','Last-Modified'=>'Thu, 01 Jan 2026 00:00:00 GMT']),
    listing('x%252Fy%2F'),
    new Response(200,['Content-Length'=>'3','ETag'=>'"test"'],'abc'),
    listing('x%252Fy%2F'),
    new Response(200,['ETag'=>'"test"','x-amz-checksum-crc32'=>$crc]),
];
$requests = [];
$handler = static function(RequestInterface $request, array $options) use (&$responses,&$requests): PromiseInterface {
    $requests[] = $request;
    if ($responses === []) throw new RuntimeException('Unexpected HTTP request.');
    $response = array_shift($responses);
    // AWS's Guzzle HTTP handler rejects HTTP client/server errors with an
    // error array; WrappedHttpHandler then parses them into AwsException.
    if ($response->getStatusCode() >= 400) {
        return new RejectedPromise([
            'exception' => new RuntimeException('Synthetic HTTP error '.$response->getStatusCode()),
            'response' => $response,
            'connection_error' => false,
        ]);
    }
    return new FulfilledPromise($response);
};
$client = new S3Client([
    'version'=>'2006-03-01','region'=>'us-east-1','endpoint'=>'https://s3.example.test',
    'use_path_style_endpoint'=>true,'credentials'=>['key'=>'fake','secret'=>'fake'],
    'http_handler'=>$handler,'retries'=>0,'response_checksum_validation'=>'when_required','http'=>['decode_content'=>false],
]);
$fs = new S3Filesystem($client,new S3Config('test-bucket'));
$files = iterator_to_array($fs->root->getIterator(),false);
checkWire(count($files)===1 && $files[0]->path->value==='x%2Fy','SDK XML key was not decoded exactly once.');
checkWire($files[0]->read()==='abc','SDK HTTP body parsing failed.');
$files[0]->write('abc');
checkWire($responses===[] && count($requests)===6,'Unexpected number of SDK requests.');
checkWire(str_contains($requests[0]->getUri()->getQuery(),'encoding-type=url'),'URL encoding was not requested.');
checkWire(str_ends_with($requests[1]->getUri()->getPath(),'/x%252Fy'),'Literal percent was not encoded in the HTTP object path.');
checkWire($requests[5]->getMethod()==='PUT' && $requests[5]->getHeaderLine('x-amz-checksum-crc32')===$crc,'CRC32 was not serialized as an HTTP header.');
// The SDK's default response mutator may hash the response before the
// application receives it. The streaming profile must not consume this body.
$streamingBody = new NoSeekStream(Utils::streamFor('abc'));
$responses = [
    new Response(200,['Content-Length'=>'3','ETag'=>'"test"']),
    listing('stream%2F'),
    new Response(200,['Content-Length'=>'3','ETag'=>'"test"','x-amz-checksum-crc32'=>$crc,'x-amz-checksum-type'=>'FULL_OBJECT'],$streamingBody),
];
$requests = [];
$stream = $fs->file('stream')->readStream();
checkWire($streamingBody->tell()===0,'SDK consumed the streaming body before it was returned.');
checkWire($stream->read(1)==='a' && $stream->getContents()==='bc','Incremental streaming checksum read failed.');
$stream->close();
checkWire($responses===[] && count($requests)===3,'Unexpected streaming request count.');
// Verify the actual HTTP serializer uses the full-object checksum and size at completion.
$part = str_repeat('z', 8 * 1024 * 1024);
$partCrc = base64_encode(hash('crc32b',$part,true));
$tailCrc = base64_encode(hash('crc32b','q',true));
$fullCrc = base64_encode(hash('crc32b',$part.'q',true));
$responses = [
    listing('multipart%2F'),
    new Response(200,['Content-Type'=>'application/xml'],
        '<InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Bucket>test-bucket</Bucket><Key>multipart</Key><UploadId>upload-test</UploadId></InitiateMultipartUploadResult>'),
    new Response(200,['ETag'=>'"part1"','x-amz-checksum-crc32'=>$partCrc]),
    new Response(200,['ETag'=>'"part2"','x-amz-checksum-crc32'=>$tailCrc]),
    new Response(200,['Content-Type'=>'application/xml'],
        '<CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Bucket>test-bucket</Bucket><Key>multipart</Key><ETag>"complete"</ETag><ChecksumCRC32>'.$fullCrc.'</ChecksumCRC32><ChecksumType>FULL_OBJECT</ChecksumType></CompleteMultipartUploadResult>'),
];
$requests = [];
$fs->file('multipart')->write($part.'q');
checkWire($responses===[] && count($requests)===5,'Unexpected multipart request count.');
checkWire($requests[1]->getHeaderLine('x-amz-checksum-type')==='FULL_OBJECT','CreateMultipartUpload did not select FULL_OBJECT.');
checkWire($requests[2]->getHeaderLine('x-amz-checksum-crc32')===$partCrc,'First part checksum mismatch on wire.');
checkWire($requests[3]->getHeaderLine('x-amz-checksum-crc32')===$tailCrc,'Last part checksum mismatch on wire.');
checkWire($requests[4]->getHeaderLine('x-amz-checksum-type')==='FULL_OBJECT','Completion checksum type mismatch on wire.');
checkWire($requests[4]->getHeaderLine('x-amz-checksum-crc32')===$fullCrc,'Completion checksum mismatch on wire.');
checkWire($requests[4]->getHeaderLine('x-amz-mp-object-size')===(string)(strlen($part)+1),'Completion object size mismatch on wire.');
// A generic HEAD 404 needs a listing confirmation. A validated explicit
// parent marker then removes the redundant parent-prefix probe on writes.
$responses = [
    new Response(404),
    listing('dir','<Contents><Key>dir%2F</Key><Size>0</Size></Contents>'),
    new Response(200,['Content-Length'=>'0','ETag'=>'"marker"']),
    listing('dir%2Ffile%2F'),
    new Response(200,['ETag'=>'"test"','x-amz-checksum-crc32'=>$crc]),
];
$requests = [];
$fs->file('dir/file')->write('abc');
checkWire($responses===[] && count($requests)===5,'Explicit parent marker was not reused.');
checkWire($requests[0]->getMethod()==='HEAD' && str_ends_with($requests[0]->getUri()->getPath(),'/dir'),'Wrong parent collision probe.');
checkWire($requests[2]->getMethod()==='HEAD' && str_ends_with($requests[2]->getUri()->getPath(),'/dir/'),'Wrong parent marker probe.');
checkWire($requests[4]->getMethod()==='PUT' && str_ends_with($requests[4]->getUri()->getPath(),'/dir/file'),'Wrong upload target.');
// Regression for missing required ListObjectsV2 Name/KeyCount fields.
foreach ([
    '<KeyCount>0</KeyCount>',
    '<Name>test-bucket</Name>',
] as $partial) {
    $responses = [new Response(200,['Content-Type'=>'application/xml'],
        '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        .$partial.'<EncodingType>url</EncodingType><IsTruncated>false</IsTruncated></ListBucketResult>')];
    $requests=[];
    try { $fs->file('foo')->write('abc'); throw new RuntimeException('Malformed list accepted.'); }
    catch (\Componenta\Filesystem\Exception\ReadException $e) { checkWire(count($requests)===1,'Malformed list permitted mutation.'); }
}
echo "SDK HTTP wire tests passed\n";

// Complete mixed page: file/directory kind checks are covered by the LIST;
// only the directory marker requires a separate non-delimited probe.
$responses = [
    listing('', '<Contents><Key>a-</Key><Size>1</Size></Contents><CommonPrefixes><Prefix>a%2F</Prefix></CommonPrefixes>', 1000, true),
    listing('a%2F','<Contents><Key>a%2F</Key><Size>0</Size></Contents>'),
];
$requests = [];
$entries = iterator_to_array($fs->root->getIterator(),false);
checkWire(array_map(static fn($e)=>$e->name,$entries)===['a-','a'],'Mixed listing returned incorrect entries.');
checkWire($entries[1] instanceof \Componenta\Filesystem\DirectoryInterface,'CommonPrefixes did not produce a directory.');
checkWire($responses===[] && count($requests)===2,'Mixed listing made redundant probes.');
checkWire(!str_contains($requests[1]->getUri()->getQuery(),'delimiter='),'Marker probe must not group descendant keys.');
echo "Mixed HTTP listing test passed\n";

// A real SDK response with 206 must preserve the status and Content-Range.
$responses = [
    new Response(200,['Content-Length'=>'3','ETag'=>'"test"']),
    listing('range%2F'),
    new Response(206,['Content-Length'=>'2','Content-Range'=>'bytes 1-2/3'],'bc'),
];
$requests=[];
checkWire($fs->file('range')->readRange(1,2)==='bc','HTTP range body was not parsed correctly.');
checkWire($responses===[] && count($requests)===3,'Unexpected HTTP range request count.');
checkWire($requests[2]->getHeaderLine('Range')==='bytes=1-2','SDK did not serialize the requested range.');
// A valid-looking checksum response with HTTP 202 must not confirm PUT.
$responses=[listing('pending%2F'),new Response(202,['ETag'=>'"test"','x-amz-checksum-crc32'=>$crc])];
$requests=[];
try { $fs->file('pending')->write('abc'); throw new RuntimeException('Pending PUT accepted as complete.'); }
catch (\Componenta\Filesystem\Exception\WriteException $e) { checkWire(count($requests)===2,'Unexpected pending PUT request count.'); }
checkWire($responses===[],'Pending PUT did not consume the expected responses.');
// Signing uses the SDK's real serializer but never accesses the bucket.
$requests=[];
$url=$fs->file('x%2Fy')->presignedReadUrl(new DateTimeImmutable('+5 minutes'));
$parsed=parse_url($url);
checkWire(is_array($parsed) && ($parsed['host']??null)==='s3.example.test','Presigned URL has wrong endpoint.');
checkWire(str_ends_with($parsed['path']??'','/x%252Fy'),'Presigned URL key was encoded incorrectly.');
parse_str($parsed['query']??'',$query);
checkWire(isset($query['X-Amz-Signature']) && preg_match('/^[0-9a-f]{64}$/D',$query['X-Amz-Signature'])===1,'Presigned URL signature is missing.');
checkWire(isset($query['X-Amz-Expires']) && (int)$query['X-Amz-Expires']>0 && (int)$query['X-Amz-Expires']<=300,'Presigned URL expiration is invalid.');
checkWire($requests===[],'Signing made a network request.');
echo "HTTP range, status and presigned URL tests passed\n";

 
// A REST-XML long Size is parsed as text by the SDK. Reject malformed or
// overflowing sizes at the adapter boundary, not by a saturating cast.
foreach (['-1','1e3','1.5','9223372036854775808'] as $badSize) {
    $responses=[listing('', '<Contents><Key>bad</Key><Size>'.$badSize.'</Size></Contents>', 1000, true)];
    $requests=[];
    try { iterator_to_array($fs->root->getIterator(),false); throw new RuntimeException('Invalid XML long size accepted.'); }
    catch (\Componenta\Filesystem\Exception\ReadException) { checkWire(count($requests)===1,'Invalid XML size permitted further requests.'); }
}
$responses=[new Response(200,['Content-Length'=>'not-a-number'])];
$requests=[];
try { $fs->file('bad')->exists(); throw new RuntimeException('Malformed HEAD Content-Length accepted.'); }
catch (\Componenta\Filesystem\Exception\ReadException) { checkWire(count($requests)===1,'Malformed HEAD permitted further requests.'); }
echo "SDK wire decimal size and framing tests passed\n";

 
// Exercise the real SDK's HTTP rejection parser, including a GET response
// body that survives in the AwsException rather than in a successful Result.
$rawError = Utils::streamFor('<Error><Code>AccessDenied</Code><Message>Denied</Message></Error>');
$responses=[
    new Response(200,['Content-Length'=>'3']),listing('denied%2F'),
    new Response(403,['Content-Type'=>'application/xml'],$rawError),
];
$requests=[];
try { $fs->file('denied')->read(); throw new RuntimeException('Forbidden GET accepted.'); }
catch (\Componenta\Filesystem\Exception\ReadException $e) {
    checkWire($e->getPrevious() instanceof \Aws\Exception\AwsException,'Lost original SDK error.');
    checkWire(!$rawError->isReadable(),'Rejected HTTP GET body was not closed.');
}
checkWire($responses===[] && count($requests)===3,'Unexpected forbidden GET request count.');
$rawError = Utils::streamFor('<Error><Code>InvalidRange</Code><Message>Range invalid</Message></Error>');
$responses=[
    new Response(200,['Content-Length'=>'4']),listing('range%2F'),
    new Response(416,['Content-Type'=>'application/xml'],$rawError),
    new Response(200,['Content-Length'=>'3']),listing('range%2F'),
];
$requests=[];
checkWire($fs->file('range')->readRange(3,1)==='','EOF after concurrent shrink was not confirmed.');
checkWire(!$rawError->isReadable(),'Rejected HTTP range body was not closed.');
checkWire($responses===[] && count($requests)===5,'Unexpected range recheck request count.');
echo "Rejected HTTP GET body cleanup tests passed\n";

 
// Real SDK error parsing retains raw bodies on HEAD, LIST and PUT as well.
foreach (['HEAD','LIST','PUT'] as $operation) {
    $errorBody=Utils::streamFor('<Error><Code>AccessDenied</Code><Message>Denied</Message></Error>');
    $responses=$operation==='PUT'?[listing('denied%2F')]:[];
    $responses[]=new Response(403,['Content-Type'=>'application/xml'],$errorBody);
    $requests=[];
    try {
        match($operation) {
            'HEAD'=>$fs->file('denied')->exists(),
            'LIST'=>iterator_to_array($fs->root->getIterator(),false),
            'PUT'=>$fs->file('denied')->write('abc'),
        };
        throw new RuntimeException('Rejected request accepted.');
    } catch (\Componenta\Filesystem\Exception\FilesystemExceptionInterface $e) {
        checkWire($e->getPrevious() instanceof \Aws\Exception\AwsException,'Lost original SDK error.');
        checkWire(!$errorBody->isReadable(),'Rejected HTTP response body was not closed.');
    }
    checkWire($responses===[] && count($requests)===($operation==='PUT'?2:1),'Unexpected rejected request count.');
}
echo "Rejected non-GET HTTP body cleanup tests passed\n";

 
// Real SDK XML parsing preserves the raw LIST field bytes. Only the adapter
// applies the explicitly selected decoding, exactly once.
$responses=[listing('', '<Contents><Key>a+b</Key><Size>1</Size></Contents><Contents><Key>a%2520b</Key><Size>1</Size></Contents><Contents><Key>a%2Bb</Key><Size>1</Size></Contents>',1000,true)];
$requests=[];
$formFs=new S3Filesystem($client,new S3Config('test-bucket',listingEncoding:\Componenta\Filesystem\S3\S3ListingEncoding::FormEncoded));
checkWire(array_map(static fn($entry)=>$entry->name,iterator_to_array($formFs->root->getIterator(),false))===['a b','a%20b','a+b'],'Form-encoded XML keys aliased.');
checkWire($responses===[] && count($requests)===1,'Unexpected form-encoded listing requests.');
$responses=[listing('', '<Contents><Key>a+b</Key><Size>1</Size></Contents>',1000,true)];
$requests=[];
try { iterator_to_array($fs->root->getIterator(),false); throw new RuntimeException('Ambiguous plus was accepted in strict mode.'); }
catch (\Componenta\Filesystem\Exception\ReadException) { checkWire(count($requests)===1,'Ambiguous encoding caused extra requests.'); }
echo "SDK wire listing encoding profile tests passed\n";
