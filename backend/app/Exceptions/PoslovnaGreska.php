<?php

namespace App\Exceptions;

/**
 * Prekršeno pravilo biblioteke (npr. „nema slobodnih primeraka"). Poruka je
 * napisana za korisnika i sme da se prikaže. Svi ostali izuzeci su interne
 * greške: idu u log, a korisnik dobija opštu poruku.
 */
class PoslovnaGreska extends \DomainException
{
}
