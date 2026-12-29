<?php

namespace App\Entity\Client;

use App\Entity\Car\Car;
use App\Repository\Client\ClientRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ClientRepository::class)]
class Client
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $lastName = null;

    #[ORM\Column(length: 255)]
    private ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    /**
     * @var Collection<int, Company>
     */
    #[ORM\OneToMany(targetEntity: Company::class, mappedBy: 'client', orphanRemoval: true)]
    private Collection $companies;

    /**
     * @var Collection<int, Car>
     */
    #[ORM\OneToMany(targetEntity: Car::class, mappedBy: 'client', orphanRemoval: true)]
    private Collection $cars;

    public function __construct()
    {
        $this->companies = new ArrayCollection();
        $this->cars = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        $this->firstName = $this->lastName = null;

        return $this;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName ?? self::splitName((string) $this->name)[0];
    }

    public function setFirstName(?string $firstName): static
    {
        $lastName = $this->getLastName();
        $this->firstName = trim((string) $firstName) ?: null;
        $this->lastName = $lastName;

        return $this->compose();
    }

    public function getLastName(): ?string
    {
        return $this->lastName ?? self::splitName((string) $this->name)[1];
    }

    public function setLastName(?string $lastName): static
    {
        $this->firstName = $this->getFirstName();
        $this->lastName = trim((string) $lastName) ?: null;

        return $this->compose();
    }

    /**
     * Split a legacy full name at the first whitespace sequence. A single
     * word is treated as the last name.
     *
     * @return array{?string, ?string}
     */
    public static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name), 2) ?: [''];

        return isset($parts[1]) ? [$parts[0], $parts[1]] : [null, $parts[0] !== '' ? $parts[0] : null];
    }

    private function compose(): static
    {
        $this->name = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    /**
     * @return Collection<int, Company>
     */
    public function getCompanies(): Collection
    {
        return $this->companies;
    }

    public function addCompany(Company $company): static
    {
        if (!$this->companies->contains($company)) {
            $this->companies->add($company);
            $company->setClient($this);
        }

        return $this;
    }

    public function removeCompany(Company $company): static
    {
        if ($this->companies->removeElement($company)) {
            // set the owning side to null (unless already changed)
            if ($company->getClient() === $this) {
                $company->setClient(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Car>
     */
    public function getCars(): Collection
    {
        return $this->cars;
    }

    public function addCar(Car $car): static
    {
        if (!$this->cars->contains($car)) {
            $this->cars->add($car);
            $car->setClient($this);
        }

        return $this;
    }

    public function removeCar(Car $car): static
    {
        if ($this->cars->removeElement($car)) {
            // set the owning side to null (unless already changed)
            if ($car->getClient() === $this) {
                $car->setClient(null);
            }
        }

        return $this;
    }
}
