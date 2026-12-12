<?php
declare(strict_types=1);

use Componenta\Filesystem\Exception\{InvalidPathException, ReadCleanupException, ReadException, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\S3\Internal\{CheckedStream, KeyMapper, ReadBuffer, UploadBuffer};
use Componenta\Filesystem\S3\S3Config;
use Componenta\Filesystem\StoragePath;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

function equal(mixed $actual, mixed $expected): void {
    if ($actual !== $expected) throw new RuntimeException('Unexpected result: ' . var_export($actual, true));
}
function throws(string $type, callable $fn): void {
    try { $fn(); } catch (Throwable $e) { if ($e instanceof $type) return; throw $e; }
    throw new RuntimeException('Expected ' . $type);
}

$mapper = new KeyMapper(new StoragePath('tenant/префикс'));
equal($mapper->file(new StoragePath('файл%2F.bin')), 'tenant/префикс/файл%2F.bin');
equal($mapper->directory(new StoragePath()), 'tenant/префикс/');
equal($mapper->child(new StoragePath('dir'), 'tenant/префикс/dir/sub/', true)->value, 'dir/sub');
throws(InvalidPathException::class, fn() => $mapper->child(new StoragePath('dir'), 'tenant/префикс/dir/sub/x', false));
throws(InvalidPathException::class, fn() => $mapper->child(new StoragePath('dir'), 'tenant/other/file', false));
throws(InvalidPathException::class, fn() => $mapper->file(new StoragePath()));
$plain = new KeyMapper(new StoragePath());
equal(strlen($plain->file(new StoragePath(str_repeat('x', 1024)))), 1024);
throws(InvalidPathException::class, fn() => $plain->directory(new StoragePath(str_repeat('x', 1024))));
throws(InvalidPathException::class, fn() => $plain->file(new StoragePath(str_repeat('x', 1025))));
throws(InvalidArgumentException::class, fn() => new S3Config('a/b'));
throws(InvalidArgumentException::class, fn() => new S3Config('bucket', partBytes: 1024));
equal((new S3Config('bucket'))->pageSize, 1000);

$stream = Utils::streamFor("ignore\x00abcdef");
$stream->read(6);
equal(iterator_to_array(UploadBuffer::parts($stream, 3, 7)), ["\x00ab", 'cde', 'f']);
equal($stream->isReadable(), true);
$stream->close();
equal(iterator_to_array(UploadBuffer::parts(Utils::streamFor(''), 3, 0)), []);
throws(SizeLimitExceededException::class, fn() => iterator_to_array(UploadBuffer::parts(Utils::streamFor('abcde'), 3, 4)));
throws(SizeLimitExceededException::class, fn() => iterator_to_array(UploadBuffer::parts(Utils::streamFor('a'), 3, 0)));

$body = Utils::streamFor("abc\x00xyz");
$checked = new CheckedStream($body, 7);
equal($checked->read(3), 'abc');
equal($checked->tell(), 3);
equal($checked->getContents(), "\x00xyz");
equal($checked->eof(), true);
$checked->close();
equal($body->isReadable(), false);
throws(ReadException::class, fn() => (new CheckedStream(Utils::streamFor('x'), 3))->getContents());
$short = new CheckedStream(Utils::streamFor('ab'), 3);
throws(ReadException::class, fn() => iterator_to_array(ReadBuffer::chunks(fn() => $short, 2, null)));
equal($short->isReadable(), false);
$buffer = new CheckedStream(Utils::streamFor('abcdefg'), 7);
equal(iterator_to_array(ReadBuffer::chunks(fn() => $buffer, 3, 7)), ['abc', 'def', 'g']);
equal($buffer->isReadable(), false);
throws(SizeLimitExceededException::class, fn() => iterator_to_array(ReadBuffer::chunks(fn() => new CheckedStream(Utils::streamFor('ab'), 2), 3, 1)));
$line = str_repeat('a', 65_535) . "\r\n";
$body = Utils::streamFor($line . "\ncd");
equal(iterator_to_array(ReadBuffer::readLines(fn() => $body, 65_537, null)), [$line, "\n", 'cd']);
throws(SizeLimitExceededException::class, fn() => iterator_to_array(ReadBuffer::readLines(fn() => Utils::streamFor('abcd'), 3, null)));
equal(iterator_to_array(ReadBuffer::readLines(fn() => Utils::streamFor(''), 1, null)), []);
/** A fault-injecting PSR-7 stream, independent of concrete SDK internals. */
final class FaultStream implements StreamInterface {
    public function __construct(private StreamInterface $inner, private bool $failClose = false, private bool $failEof = false, private ?int $maxRead = null, private bool $stall = false, private bool $failDetach = false) {}
    public int $closeCalls = 0;
    public int $detachCalls = 0;
    public function __toString(): string { return (string)$this->inner; }
    public function close(): void { ++$this->closeCalls; $this->inner->close(); if ($this->failClose) throw new RuntimeException('injected close'); }
    public function detach(): mixed { ++$this->detachCalls; if ($this->failDetach) { $this->inner->close(); throw new RuntimeException('injected detach'); } return $this->inner->detach(); }
    public function getSize(): ?int { return $this->inner->getSize(); }
    public function tell(): int { return $this->inner->tell(); }
    public function eof(): bool { if ($this->failEof) throw new RuntimeException('injected EOF'); return $this->inner->eof(); }
    public function isSeekable(): bool { return $this->inner->isSeekable(); }
    public function seek(int $offset,int $whence=SEEK_SET): void { $this->inner->seek($offset,$whence); }
    public function rewind(): void { $this->inner->rewind(); }
    public function isWritable(): bool { return $this->inner->isWritable(); }
    public function write(string $string): int { return $this->inner->write($string); }
    public function isReadable(): bool { return $this->inner->isReadable(); }
    public function read(int $length): string { return $this->stall ? '' : $this->inner->read(min($length,$this->maxRead ?? $length)); }
    public function getContents(): string { return $this->inner->getContents(); }
    public function getMetadata(?string $key=null): mixed { return $this->inner->getMetadata($key); }
}
$bad = new FaultStream(Utils::streamFor('abc'),failClose:true);
try { iterator_to_array(ReadBuffer::readLines(fn() => $bad,2,null)); throw new RuntimeException('Expected cleanup failure'); }
catch (ReadCleanupException $e) { equal($e->readFailure instanceof SizeLimitExceededException,true); equal($e->getPrevious()->getMessage(),'injected close'); }
equal($bad->isReadable(), false);
$bad = new FaultStream(Utils::streamFor('abc'),failEof:true);
throws(WriteException::class, fn() => iterator_to_array(UploadBuffer::parts($bad,2,10)));
equal($bad->isReadable(), true); $bad->close();
$bad = new CheckedStream(new FaultStream(Utils::streamFor('abc'),failEof:true),3);
throws(ReadException::class, fn() => $bad->eof()); $bad->close();
$raw = Utils::streamFor('abcdef');
equal(iterator_to_array(ReadBuffer::chunks(fn()=>$raw,3,null)),['abc','def']);
equal($raw->isReadable(),false);
foreach (['ab','Bad-Bucket','a..b','192.168.0.1','192.168.005.004','test--x-s3','test-s3alias','a:b','a?b','xn--bucket','sthree-bucket','amzn-s3-demo-bucket'] as $name) {
    throws(InvalidArgumentException::class, fn()=>new S3Config($name));
}
equal((new S3Config('a.b'))->bucket,'a.b');
$shortInput = new FaultStream(Utils::streamFor("a\x00bcdef"),maxRead:1);
equal(iterator_to_array(UploadBuffer::parts($shortInput,3,7)),["a\x00b",'cde','f']);
equal($shortInput->isReadable(),true); $shortInput->close();
$shortOutput = new CheckedStream(new FaultStream(Utils::streamFor('abcdefg'),maxRead:1),7);
equal(iterator_to_array(ReadBuffer::chunks(fn()=>$shortOutput,3,7)),['abc','def','g']);
$stalled = new FaultStream(Utils::streamFor('abc'),stall:true);
throws(WriteException::class,fn()=>iterator_to_array(UploadBuffer::parts($stalled,3,3)));
equal($stalled->isReadable(),true); $stalled->close();
$stalled = new CheckedStream(new FaultStream(Utils::streamFor('abc'),stall:true),3);
throws(ReadException::class,fn()=>iterator_to_array(ReadBuffer::chunks(fn()=>$stalled,3,3)));
equal($stalled->isReadable(),false);
// Detect overlong bodies, invalid empty framing, and checksum mismatch even
// when the caller reads exactly the advertised length without a final eof() call.
foreach ([['abcd',3], ['x',0]] as [$bytes,$size]) {
    $bad = new CheckedStream(Utils::streamFor($bytes),$size);
    throws(ReadException::class,fn()=> $bad->getContents());
    throws(ReadException::class,fn()=> $bad->eof()); // sticky error, never successful EOF
    $bad->close();
}
$expected = base64_encode(hash('crc32b','abc',true));
$checked = new CheckedStream(Utils::streamFor('abc'),3,$expected);
equal($checked->read(3),'abc');
equal($checked->eof(),true); $checked->close();
$checked = new CheckedStream(Utils::streamFor('abd'),3,$expected);
throws(ReadException::class,fn()=> $checked->read(3));
throws(ReadException::class,fn()=> $checked->eof()); $checked->close();
$checked = new CheckedStream(Utils::streamFor(''),0,base64_encode(hash('crc32b','',true)));
equal($checked->eof(),true); $checked->close();
// Only complete earlier blocks are visible when final CRC verification fails.
$raw = new FaultStream(Utils::streamFor('abcd'), failClose: true, maxRead: 1);
$checked = new CheckedStream($raw, 4, base64_encode(hash('crc32b', 'abce', true)));
$chunks = ReadBuffer::chunks(fn() => $checked, 2, 4);
equal($chunks->current(), 'ab');
try {
    $chunks->next();
    throw new RuntimeException('Expected final read and cleanup failure.');
} catch (ReadCleanupException $e) {
    equal($e->readFailure instanceof ReadException, true);
    equal($e->readFailure->getMessage(), 'S3 response CRC32 does not match the advertised full-object checksum.');
    equal($e->getPrevious()->getMessage(), 'injected close');
}
equal($raw->closeCalls, 1);

// Randomized differential check: binary data, position, exact bounds, arbitrary chunk lengths.
mt_srand(921873);
for ($i=0;$i<500;$i++) {
    $data=''; for ($j=0,$n=mt_rand(0,200);$j<$n;$j++) $data.=chr(mt_rand(0,255));
    $position=mt_rand(0,strlen($data)); $rest=substr($data,$position); $size=mt_rand(1,32);
    $source=Utils::streamFor($data); $source->seek($position);
    equal(iterator_to_array(UploadBuffer::parts($source,$size,strlen($rest))),str_split($rest,$size));
    equal($source->isReadable(),true); $source->close();
    $source=new CheckedStream(Utils::streamFor($rest),strlen($rest));
    equal(iterator_to_array(ReadBuffer::chunks(fn()=>$source,$size,strlen($rest))),str_split($rest,$size));
    $expected=preg_split('/(?<=\\n)/',$rest,-1,PREG_SPLIT_NO_EMPTY);
    $source=new CheckedStream(Utils::streamFor($rest),strlen($rest));
    equal(iterator_to_array(ReadBuffer::readLines(fn()=>$source,max(1,strlen($rest)),strlen($rest))),$expected);
}
echo "Buffer/key/config tests passed (500 randomized cases)\n";

// A live wrapper cannot have two independent owners of the same stream/hash.
$raw = Utils::streamFor('abc');
$guard = new CheckedStream($raw, 3, base64_encode(hash('crc32b','abc',true)));
throws(Error::class, fn()=>clone $guard);
throws(LogicException::class,fn()=>serialize($guard));
equal($guard->read(1),'a');
equal((string)$guard,'bc');
$guard->close();
$guard->close();
equal($guard->getSize(),null);
equal($guard->isReadable(),false);
equal($guard->detach(),null);
// PSR-7 detach transfers raw ownership and invalidates the wrapper. It is an
// explicit escape from framing/CRC verification, never an implicit success.
$guard = new CheckedStream(Utils::streamFor('abc'),3);
equal($guard->read(1),'a');
$resource = $guard->detach();
equal(is_resource($resource),true);
equal(stream_get_contents($resource),'bc');
equal($guard->getSize(),null);
equal($guard->isReadable(),false);
throws(ReadException::class,fn()=> $guard->getContents());
$guard->close();
equal(is_resource($resource),true);
fclose($resource);

// A close/detach implementation may throw AFTER releasing its resource.
// A second release or reading through the wrapper is unsafe in that state.
$raw = new FaultStream(Utils::streamFor('abc'),failClose:true);
$guard = new CheckedStream($raw,3);
throws(RuntimeException::class,fn()=> $guard->close());
equal($guard->isReadable(),false);
equal($guard->getSize(),null);
throws(ReadException::class,fn()=> $guard->read(1));
$guard->close();
equal($raw->closeCalls,1);
$raw = new FaultStream(Utils::streamFor('abc'),failDetach:true);
$guard = new CheckedStream($raw,3);
throws(RuntimeException::class,fn()=> $guard->detach());
equal($guard->detach(),null);
$guard->close();
equal($raw->detachCalls,1);
equal($raw->closeCalls,0);
throws(ReadException::class,fn()=> $guard->getContents());

// String uploads must partition the original bytes directly, with no temp-file
// copy that can silently shorten the source on a partial fwrite().
mt_srand(81631);
for ($i=0; $i<500; ++$i) {
    $data=''; for ($j=0,$n=mt_rand(0,200);$j<$n;++$j) $data.=chr(mt_rand(0,255));
    $partSize=mt_rand(1,32);
    equal(iterator_to_array(UploadBuffer::stringParts($data,$partSize)),str_split($data,$partSize));
}
throws(InvalidArgumentException::class,fn()=>iterator_to_array(UploadBuffer::stringParts('abc',0)));
echo "String-part differential tests passed (500 randomized cases)\n";
