<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Bounded ZIP32 writer. WebP is already compressed, so entries use STORE. */
final class ExportZip
{
    private array $directory=[];

    public function __construct(private ExportFile $output) {}

    public function add(string $name,mixed $input,int $bytes):bool
    {
        if(!preg_match('~\A(?:data\.json|photos/[a-f0-9]{64}\.webp)\z~D',$name)||isset($this->directory[$name]))throw new \LogicException('Invalid export entry');
        $offset=$this->output->size();
        $flags=8; // CRC and sizes are emitted after the streamed entry.
        $date=33; // DOS epoch, January 1, 1980. Snapshot date lives in data.json.
        $this->output->write(pack('VvvvvvVVVvv',0x04034b50,20,$flags,0,0,$date,0,0,0,strlen($name),0).$name);
        $hash=hash_init('crc32b');
        $remaining=$bytes;
        while($remaining>0){
            $part=@fread($input,min($remaining,65536));
            if($part===false||$part===''){
                $this->output->truncate($offset);
                return false;
            }
            $remaining-=strlen($part);hash_update($hash,$part);
            $this->output->write($part);
        }
        $crc=(int)hexdec(hash_final($hash));
        $this->output->write(pack('VVVV',0x08074b50,$crc,$bytes,$bytes));
        $this->directory[$name]=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,$flags,0,0,$date,$crc,$bytes,$bytes,strlen($name),0,0,0,0,0,$offset).$name;
        return true;
    }

    public function finish():void
    {
        $offset=$this->output->size();
        foreach($this->directory as $entry)$this->output->write($entry);
        $count=count($this->directory);
        $this->output->write(pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$this->output->size()-$offset,$offset,0));
    }
}
