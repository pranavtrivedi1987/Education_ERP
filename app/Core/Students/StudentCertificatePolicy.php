<?php
declare(strict_types=1);

namespace EducationERP\Core\Students;

use InvalidArgumentException;

final class StudentCertificatePolicy
{
    public const TYPES = ['bonafide','study','character','transfer'];

    public static function validate(string $type,string $purpose,string $issueDate): array
    {
        if(!in_array($type,self::TYPES,true)) throw new InvalidArgumentException('Select a supported certificate type.');
        $purpose=trim($purpose);
        if($purpose===''||mb_strlen($purpose)>500) throw new InvalidArgumentException('Provide the certificate purpose (up to 500 characters).');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$issueDate);
        if(!$date||$date->format('Y-m-d')!==$issueDate) throw new InvalidArgumentException('Enter a valid certificate issue date.');
        return ['certificate_type'=>$type,'purpose'=>$purpose,'issue_date'=>$issueDate];
    }

    public static function validateRevocationReason(string $reason): string
    {
        $reason=trim($reason);
        if($reason===''||mb_strlen($reason)>500) throw new InvalidArgumentException('Provide a revocation reason (up to 500 characters).');
        return $reason;
    }

    public static function certificateNumber(string $date,string $random): string
    {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||!preg_match('/^[A-Fa-f0-9]{12}$/',$random)) {
            throw new InvalidArgumentException('Invalid certificate number components.');
        }
        return 'CERT-'.str_replace('-','',$date).'-'.strtoupper($random);
    }
}
