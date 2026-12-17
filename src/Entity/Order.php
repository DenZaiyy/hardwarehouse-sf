<?php

namespace App\Entity;

use App\Enum\AddressType;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Repository\OrderRepository;
use App\Trait\TimestampTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_REFERENCE', fields: ['reference'])]
#[ORM\UniqueConstraint(name: 'UNIQ_ORDER_STRIPE_PAYMENT_INTENT_ID', fields: ['stripePaymentIntentId'])]
#[UniqueEntity(fields: ['reference'], message: 'There is already an order with this reference')]
#[ORM\Table(name: '`order`')]
#[ORM\HasLifecycleCallbacks]
class Order
{
    use TimestampTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private ?string $userFullNameSnapshot = null;

    // La suppression d'un compte détache ses commandes : pièces comptables conservées dix ans (B9)
    #[ORM\ManyToOne(inversedBy: 'orders')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $user = null;

    /**
     * @var Collection<int, OrderLine>
     */
    #[ORM\OneToMany(targetEntity: OrderLine::class, mappedBy: 'order', orphanRemoval: true, cascade: ['persist', 'remove'])]
    private Collection $orderLines;

    #[ORM\Column(length: 50, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::PENDING;

    /**
     * Adresse de confirmation : celle du compte, ou celle saisie dans le tunnel pour un achat sans
     * compte. Vide pour les commandes sans compte passées avant son ajout.
     */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $customerEmail = null;

    /** Choisi dans la boutique ; la session Stripe ne propose que ce moyen. */
    #[ORM\Column(length: 20, enumType: PaymentMethod::class)]
    private PaymentMethod $paymentMethod = PaymentMethod::CARD;

    #[ORM\OneToOne(mappedBy: 'order', cascade: ['persist', 'remove'])]
    private ?Invoice $invoice = null;

    #[ORM\OneToOne(mappedBy: 'order', cascade: ['persist', 'remove'])]
    private ?CreditNote $creditNote = null;

    /** Date de la déclaration de rétractation du client, envoyée dans son accusé de réception (article L221-21). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $withdrawalRequestedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $refundedAt = null;

    /** Remboursement Stripe (re_…), absent pour un remboursement fait dans le tableau de bord de Stripe. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $stripeRefundId = null;

    #[ORM\Column(length: 50)]
    private ?string $reference = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $subtotal = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $shippingAmount = null;

    /**
     * Transporteur choisi dans le tunnel, figé à la commande comme le nom du client : il peut être renommé ou supprimé
     * ensuite. Sans lui, seul le prix de la livraison restait (B86). Null pour les commandes antérieures.
     */
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $carrierNameSnapshot = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $discountAmount = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $taxAmount = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $totalAmount = null;

    #[ORM\Column(length: 10)]
    private ?string $currency = null;

    /**
     * Stripe PaymentIntent id, recorded from the first webhook event that carries it: since Stripe
     * API 2022-08-01, a Checkout Session is created without a PaymentIntent.
     * The single reliable key to resolve charge/refund/dispute webhook events, which
     * carry no order_reference metadata of their own (see StripePaymentEventHandler).
     */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $stripePaymentIntentId = null;

    /**
     * Id of the last Stripe event that mutated this order, for webhook idempotency
     * (Stripe redelivers events on retry).
     */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $lastStripeEventId = null;

    /**
     * @var Collection<int, Shipment>
     */
    #[ORM\OneToMany(targetEntity: Shipment::class, mappedBy: 'order', orphanRemoval: true, cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $shipment;

    /**
     * @var Collection<int, OrderAddress>
     */
    #[ORM\OneToMany(targetEntity: OrderAddress::class, mappedBy: 'order', orphanRemoval: true, cascade: ['persist', 'remove'])]
    private Collection $orderAddresses;

    public function __construct()
    {
        $this->orderLines = new ArrayCollection();
        $this->shipment = new ArrayCollection();
        $this->orderAddresses = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserFullNameSnapshot(): ?string
    {
        return $this->userFullNameSnapshot;
    }

    /** Nom du client tel que facturé, repris par la déclaration de rétractation, sinon le nom gardé à la commande. */
    public function getCustomerName(): ?string
    {
        foreach ($this->getOrderAddresses() as $address) {
            if (AddressType::BILLING === $address->getType()) {
                $name = trim(\sprintf('%s %s', $address->getFirstName(), $address->getLastName()));

                return '' !== $name ? $name : $this->userFullNameSnapshot;
            }
        }

        return $this->userFullNameSnapshot;
    }

    public function setUserFullNameSnapshot(string $userFullNameSnapshot): static
    {
        // Simple copie pour l'affichage, bornée à sa colonne : un prénom et un nom de 50 caractères
        // chacun, séparés par une espace, en font 101
        $this->userFullNameSnapshot = mb_substr($userFullNameSnapshot, 0, 100);

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * @return Collection<int, OrderLine>
     */
    public function getOrderLines(): Collection
    {
        return $this->orderLines;
    }

    public function addOrderLine(OrderLine $orderLine): static
    {
        if (!$this->orderLines->contains($orderLine)) {
            $this->orderLines->add($orderLine);
            $orderLine->setOrder($this);
        }

        return $this;
    }

    public function removeOrderLine(OrderLine $orderLine): static
    {
        if ($this->orderLines->removeElement($orderLine)) {
            // set the owning side to null (unless already changed)
            if ($orderLine->getOrder() === $this) {
                $orderLine->setOrder(null);
            }
        }

        return $this;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function setStatus(OrderStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCustomerEmail(): ?string
    {
        return $this->customerEmail;
    }

    public function setCustomerEmail(?string $customerEmail): static
    {
        $this->customerEmail = $customerEmail;

        return $this;
    }

    /** Nombre d'articles : la somme des quantités des lignes. */
    public function getItemCount(): int
    {
        return array_sum($this->orderLines->map(static fn (OrderLine $line): int => $line->getQuantity() ?? 0)->toArray());
    }

    public function getPaymentMethod(): PaymentMethod
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(PaymentMethod $paymentMethod): static
    {
        $this->paymentMethod = $paymentMethod;

        return $this;
    }

    public function getCreditNote(): ?CreditNote
    {
        return $this->creditNote;
    }

    public function setCreditNote(CreditNote $creditNote): static
    {
        if ($creditNote->getOrder() !== $this) {
            $creditNote->setOrder($this);
        }
        $this->creditNote = $creditNote;

        return $this;
    }

    public function getWithdrawalRequestedAt(): ?\DateTimeImmutable
    {
        return $this->withdrawalRequestedAt;
    }

    public function setWithdrawalRequestedAt(?\DateTimeImmutable $withdrawalRequestedAt): static
    {
        $this->withdrawalRequestedAt = $withdrawalRequestedAt;

        return $this;
    }

    public function getRefundedAt(): ?\DateTimeImmutable
    {
        return $this->refundedAt;
    }

    public function setRefundedAt(?\DateTimeImmutable $refundedAt): static
    {
        $this->refundedAt = $refundedAt;

        return $this;
    }

    public function getStripeRefundId(): ?string
    {
        return $this->stripeRefundId;
    }

    public function setStripeRefundId(?string $stripeRefundId): static
    {
        $this->stripeRefundId = $stripeRefundId;

        return $this;
    }

    public function getInvoice(): ?Invoice
    {
        return $this->invoice;
    }

    public function setInvoice(Invoice $invoice): static
    {
        // set the owning side of the relation if necessary
        if ($invoice->getOrder() !== $this) {
            $invoice->setOrder($this);
        }

        $this->invoice = $invoice;

        return $this;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(string $reference): static
    {
        $this->reference = $reference;

        return $this;
    }

    public function getSubtotal(): ?string
    {
        return $this->subtotal;
    }

    public function setSubtotal(string $subtotal): static
    {
        $this->subtotal = $subtotal;

        return $this;
    }

    public function getShippingAmount(): ?string
    {
        return $this->shippingAmount;
    }

    public function setShippingAmount(string $shippingAmount): static
    {
        $this->shippingAmount = $shippingAmount;

        return $this;
    }

    public function getCarrierNameSnapshot(): ?string
    {
        return $this->carrierNameSnapshot;
    }

    public function setCarrierNameSnapshot(?string $carrierNameSnapshot): static
    {
        $this->carrierNameSnapshot = $carrierNameSnapshot;

        return $this;
    }

    public function getDiscountAmount(): ?string
    {
        return $this->discountAmount;
    }

    public function setDiscountAmount(string $discountAmount): static
    {
        $this->discountAmount = $discountAmount;

        return $this;
    }

    public function getTaxAmount(): ?string
    {
        return $this->taxAmount;
    }

    public function setTaxAmount(string $taxAmount): static
    {
        $this->taxAmount = $taxAmount;

        return $this;
    }

    public function getTotalAmount(): ?string
    {
        return $this->totalAmount;
    }

    public function setTotalAmount(string $totalAmount): static
    {
        $this->totalAmount = $totalAmount;

        return $this;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getStripePaymentIntentId(): ?string
    {
        return $this->stripePaymentIntentId;
    }

    public function setStripePaymentIntentId(?string $stripePaymentIntentId): static
    {
        $this->stripePaymentIntentId = $stripePaymentIntentId;

        return $this;
    }

    public function getLastStripeEventId(): ?string
    {
        return $this->lastStripeEventId;
    }

    public function setLastStripeEventId(?string $lastStripeEventId): static
    {
        $this->lastStripeEventId = $lastStripeEventId;

        return $this;
    }

    /**
     * @return Collection<int, Shipment>
     */
    public function getShipment(): Collection
    {
        return $this->shipment;
    }

    public function addShipment(Shipment $shipment): static
    {
        if (!$this->shipment->contains($shipment)) {
            $this->shipment->add($shipment);
            $shipment->setOrder($this);
        }

        return $this;
    }

    public function removeShipment(Shipment $shipment): static
    {
        if ($this->shipment->removeElement($shipment)) {
            // set the owning side to null (unless already changed)
            if ($shipment->getOrder() === $this) {
                $shipment->setOrder(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, OrderAddress>
     */
    public function getOrderAddresses(): Collection
    {
        return $this->orderAddresses;
    }

    public function addOrderAddress(OrderAddress $orderAddress): static
    {
        if (!$this->orderAddresses->contains($orderAddress)) {
            $this->orderAddresses->add($orderAddress);
            $orderAddress->setOrder($this);
        }

        return $this;
    }

    public function removeOrderAddress(OrderAddress $orderAddress): static
    {
        if ($this->orderAddresses->removeElement($orderAddress)) {
            // set the owning side to null (unless already changed)
            if ($orderAddress->getOrder() === $this) {
                $orderAddress->setOrder(null);
            }
        }

        return $this;
    }
}
