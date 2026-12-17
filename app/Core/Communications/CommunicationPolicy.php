<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Communications;

use InvalidArgumentException;

final class CommunicationPolicy
{
    public static function validateAnnouncement(string $title,string $body,string $priority,?string $expiresAt): array
    {
        $title=trim($title);$body=trim($body);
        if($title===''||mb_strlen($title)>200) throw new InvalidArgumentException('Announcement title is required and must be at most 200 characters.');
        if($body===''||mb_strlen($body)>10000) throw new InvalidArgumentException('Announcement text is required and must be at most 10,000 characters.');
        if(!in_array($priority,['normal','important','urgent'],true)) throw new InvalidArgumentException('Select a valid announcement priority.');
        if($expiresAt!==null){
            $date=\\DateTimeImmutable::createFromFormat('!Y-m-d',$expiresAt);
            if(!$date||$date->format('Y-m-d')!==$expiresAt) throw new InvalidArgumentException('Enter a valid announcement expiry date.');
            if($expiresAt<(new \\DateTimeImmutable('today'))->format('Y-m-d')) throw new InvalidArgumentException('Announcement expiry cannot be in the past.');
            $expiresAt=$date->format('Y-m-d').' 23:59:59';
        }
        return ['title'=>$title,'body'=>$body,'priority'=>$priority,'expires_at'=>$expiresAt];
    }
}
