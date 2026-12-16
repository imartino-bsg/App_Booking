<?php

declare(strict_types=1);

namespace App\Auth;

use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Security\Csrf;
use App\Security\Session;

final class CustomerAuth
{
    private const KEY = 'customer_id';

    public function __construct(private readonly Session $session, private readonly CustomerRepository $customers)
    {
    }

    public function login(Customer $c): void
    {
        $this->session->regenerate();
        $this->session->remove(Csrf::SESSION_KEY); // nuovo token CSRF per la sessione autenticata
        $this->session->set(self::KEY, $c->id);
        $this->session->remove('pending_google');
    }

    public function current(): ?Customer
    {
        $id = $this->session->get(self::KEY);

        return is_int($id) ? $this->customers->findById($id) : null;
    }

    public function logout(): void
    {
        $this->session->remove(self::KEY);
        $this->session->remove('pending_google');
        $this->session->regenerate();
    }
}
