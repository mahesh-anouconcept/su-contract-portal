<?php

namespace App\Enums;

/** Who pays for an order line: the employer (the contract's invoice) or the person (their card). */
enum Payer: string
{
    case Employer = 'employer';
    case Employee = 'employee';
}
