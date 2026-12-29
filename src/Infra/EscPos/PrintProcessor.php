<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\EscPos;

use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\MultiplePrintConnector;
use Mike42\Escpos\Printer;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Veliu\OrderPrinter\Domain\Address\Address;
use Veliu\OrderPrinter\Domain\Order\Order;
use Veliu\OrderPrinter\Domain\Order\OrderItem;
use Veliu\OrderPrinter\Domain\Order\OrderRepositoryInterface;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptPositionGenerator;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptText;
use Veliu\OrderPrinter\Domain\Service\PrintOrderProcessorInterface;

/** @psalm-api  */
final readonly class PrintProcessor implements PrintOrderProcessorInterface
{
    /** Free text from the order is capped (with "...") so one order cannot run the paper roll empty. */
    public const int MAX_COMMENT = 500;
    public const int MAX_FIELD = 100;
    public const int MAX_POSITION = 300;

    /** The time zone of the shop. The printer has no setting for it. */
    private const string TIME_ZONE = 'Europe/Berlin';
    /** Characters in a line at double width: half of the 42 columns. */
    private const int WIDE_COLUMNS = 21;
    private const array WEEKDAYS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];

    /** @psalm-var non-empty-string */
    private string $fileDirectory;
    private ReceiptPositionGenerator $receiptPositionGenerator;

    /** @psalm-api  */
    public function __construct(
        #[Autowire(env: 'PRINTER_DSN')]
        private string $printerDsn,
        #[Autowire(env: 'DATA_DIR')]
        string $dataDirectory,
        /* @psalm-param non-empty-string $projectDir */
        #[Autowire(param: 'kernel.project_dir')]
        string $projectDir,
        private OrderRepositoryInterface $orderRepository,
        private ClockInterface $clock,
        private PrintConnectorFactory $connectorFactory = new PrintConnectorFactory(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $this->fileDirectory = $projectDir.$dataDirectory;
        $this->receiptPositionGenerator = new ReceiptPositionGenerator();
    }

    #[\Override]
    public function __invoke(Order $order, bool $markInProgress): bool
    {
        $this->createReceiptDirectoryIfNotExists();
        $file = $this->fileDirectory.sprintf('%s_%s.txt', str_replace('/', '-', $order->number), $order->createdAt->format('Y-m-d_H-i-s'));

        // Connect first: no copy of a receipt that never had a printer. The copy comes first in the list, so it is
        // closed when the printer throws. It keeps the unchecked connector of the library: a full disk must not
        // make a printed receipt look like a failed one.
        $printerConnector = $this->connectorFactory->create($this->printerDsn);
        $connector = new MultiplePrintConnector(new FilePrintConnector($file), $printerConnector);

        $printer = new Printer($connector);

        try {
            $printer->initialize();
            $printer->setTextSize(1, 2);
            $printer = $this->setHeader($printer, $order);
            if (!$order->isPickup) {
                $printer = $this->setAddress($printer, $order->address);
            }
            // discounts stand below the dishes, in a block of their own
            $printer = $this->setOrderItems($printer, array_filter($order->items, static fn (OrderItem $item) => !$item->isDiscount));
            $printer = $this->setOrderItems($printer, array_filter($order->items, static fn (OrderItem $item) => $item->isDiscount));
            $printer = $this->setTotals($printer, $order);

            $printer->feed(2);
            $printer->cut(Printer::CUT_PARTIAL);
        } finally {
            $printer->close();
        }

        // dummy:// prints nothing, so it must not claim the order was printed: the order stays
        // "open" and is picked up again by every poll. This makes a dummy:// instance a safe
        // dry run against a live shop (receipt copies are still archived).
        if ($markInProgress && $order->isNew && !$this->isDryRun()) {
            $this->orderRepository->markInProgress($order);
        }

        // "Gedruckt um" in the backoffice and the end of a "Jetzt drucken" request. The receipt
        // is out at this point, so a failure here must not make Messenger print it again.
        if (!$this->isDryRun()) {
            try {
                $this->orderRepository->markPrinted($order);
            } catch (\Throwable $e) {
                $this->logger->warning('Order {orderNumber} printed, but storing the print time failed: {error}', [
                    'orderNumber' => $order->number,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return !$this->isDryRun();
    }

    private function isDryRun(): bool
    {
        return PrinterScheme::Dummy === PrinterDsn::parse($this->printerDsn)->scheme;
    }

    private function setHeader(Printer $printer, Order $order): Printer
    {
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setTextSize(2, 2);
        $printer->text(ReceiptText::line($order->shippingMethodName, self::MAX_FIELD)."\n");
        $printer->feed(1);
        if ([] !== $lines = $this->preorderLines($order)) {
            // every line is filled up, so the block is as wide as the receipt and has straight edges
            $printer->setReverseColors(true);
            $printer->text(implode("\n", array_map(static fn (string $line) => str_pad($line, self::WIDE_COLUMNS, ' ', \STR_PAD_BOTH), $lines)));
            $printer->setReverseColors(false);
            $printer->text("\n");
            $printer->setTextSize(1, 2);
            $printer->feed(1);
        }
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $printer->setTextSize(1, 2);
        $printer->text(sprintf("Bestellnummer: %s\n", ReceiptText::line($order->number, self::MAX_FIELD)));
        $printer->text(sprintf("Bestellzeitpunkt: %s\n", $order->createdAt
            ->setTimezone(new \DateTimeZone(self::TIME_ZONE))
            ->format('d.m.Y H:i:s')));
        if ($customerComment = ReceiptText::nullableText($order->customerComment)) {
            $printer->text(ReceiptText::text($customerComment, self::MAX_COMMENT)."\n");
        }
        $printer->text($this->getDivider());

        return $printer;
    }

    /**
     * The block on the receipt of an order for another day than the one it was placed on, empty for every
     * other order. "NICHT HEUTE" while the day its receipt is due has not come, by the clock at the moment
     * of printing: a retried job may print on another day than it was queued.
     *
     * @return list<string> ASCII only, so the characters are the same in every code page
     */
    private function preorderLines(Order $order): array
    {
        if (null === $order->wishedAt || self::day($order->wishedAt) === self::day($order->createdAt)) {
            return [];
        }

        $wishedAt = $order->wishedAt->setTimezone(new \DateTimeZone(self::TIME_ZONE));
        $lines = ['VORBESTELLUNG', self::WEEKDAYS[(int) $wishedAt->format('w')].' '.$wishedAt->format('d.m. H:i')];
        // Usually the day of the service: an order for 00:30 may belong to the evening before. It is the day
        // before the service when the kitchen has to start before midnight. Known limit: a receipt printed
        // by hand on that day has no "NICHT HEUTE", also hours before the kitchen starts.
        if (self::day($this->clock->now()) < self::day($order->printAt ?? $order->wishedAt)) {
            array_unshift($lines, 'NICHT HEUTE');
        }

        return $lines;
    }

    /** Calendar day in the shop, comparable as text. */
    private static function day(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
    }

    private function setAddress(Printer $printer, Address $address): Printer
    {
        $printer->text(ReceiptText::line($address->name, self::MAX_FIELD)."\n");
        $printer->text(ReceiptText::line($address->street, self::MAX_FIELD)."\n");
        if ($additional = ReceiptText::nullableLine($address->additional)) {
            $printer->text(ReceiptText::line($additional, self::MAX_FIELD)."\n");
        }
        $printer->text(ReceiptText::line($address->city, self::MAX_FIELD)."\n");
        // orders from the Shopware Admin or an import may have no phone number (#75)
        if ($phone = ReceiptText::nullableLine($address->phone)) {
            $printer->text(ReceiptText::line($phone, self::MAX_FIELD)."\n");
        }

        $printer->text($this->getDivider());

        return $printer;
    }

    private function createReceiptDirectoryIfNotExists(): void
    {
        $filesystem = new Filesystem();
        $filesystem->exists($this->fileDirectory) || $filesystem->mkdir($this->fileDirectory);
    }

    /**
     * @param OrderItem[] $items
     */
    private function setOrderItems(Printer $printer, array $items): Printer
    {
        if ([] === $items) {
            return $printer;
        }

        foreach ($items as $item) {
            $position = ReceiptText::line(($this->receiptPositionGenerator)($item), self::MAX_POSITION);
            $leftColumn = sprintf('%dx %s', $item->quantity, $position);
            $rightColumn = sprintf('%s €', $item->price);
            // +/- mark the ingredients of a dish; in the name of a discount ("-10% Rabatt") they are text
            $this->addTwoColumnsRow($printer, $leftColumn, $rightColumn, highlight: !$item->isDiscount);
        }

        $printer->text($this->getDivider());

        return $printer;
    }

    private function setTotals(Printer $printer, Order $order): Printer
    {
        $this->addTwoColumnsRow($printer, 'Lieferkosten:', $order->shippingCost.' €');
        $this->addTwoColumnsRow($printer, 'Gesamt:', $order->totalPrice.' €');

        return $printer;
    }

    private function addTwoColumnsRow(Printer $printer, string $leftColumn, string $rightColumn, int $width = 42, bool $highlight = true): void
    {
        $valueWidth = mb_strlen($rightColumn);
        $maxLabelWidth = $width - $valueWidth - 1; // 1 is minimum spacing

        if (mb_strlen($leftColumn) <= $maxLabelWidth) {
            $this->printSingleLineRow($printer, $leftColumn, $rightColumn, $width, $highlight);

            return;
        }

        $this->printMultiLineRow($printer, $leftColumn, $rightColumn, $maxLabelWidth, $width, $highlight);
    }

    private function printSingleLineRow(Printer $printer, string $leftColumn, string $rightColumn, int $width, bool $highlight): void
    {
        $words = explode(' ', $leftColumn);
        $processedLength = 0;

        foreach ($words as $i => $word) {
            if ($i > 0) {
                $printer->text(' ');
                ++$processedLength;
            }

            if ($highlight && (str_starts_with($word, '+') || str_starts_with($word, '-'))) {
                $printer->setReverseColors(true);
                $printer->text($word);
                $printer->setReverseColors(false);
            } else {
                $printer->text($word);
            }
            $processedLength += mb_strlen($word);
        }

        $spacing = $width - ($processedLength + mb_strlen($rightColumn));
        $printer->text(str_repeat(' ', max(1, $spacing)));
        $printer->text($rightColumn."\n");
    }

    private function printMultiLineRow(Printer $printer, string $leftColumn, string $rightColumn, int $maxLabelWidth, int $width, bool $highlight): void
    {
        $words = explode(' ', $leftColumn);
        $currentLine = '';
        $isFirstLine = true;

        foreach ($words as $word) {
            $testLine = $currentLine ? "$currentLine $word" : $word;

            if (mb_strlen($testLine) <= $maxLabelWidth) {
                $currentLine = $testLine;
                continue;
            }

            if ($currentLine) {
                if ($isFirstLine) {
                    // First line includes the right column
                    $this->printSingleLineRow($printer, $currentLine, $rightColumn, $width, $highlight);
                    $isFirstLine = false;
                } else {
                    // Continuation lines are indented and don't include the right column
                    $printer->text('    '); // 4 spaces indent
                    $this->printSingleLineRow($printer, $currentLine, '', $width, $highlight);
                }
                $currentLine = $word;
            }
        }

        if ($currentLine) {
            if ($isFirstLine) {
                $this->printSingleLineRow($printer, $currentLine, $rightColumn, $width, $highlight);
            } else {
                $printer->text('    '); // 4 spaces indent
                $this->printSingleLineRow($printer, $currentLine, '', $width, $highlight);
            }
        }
    }

    private function getDivider(): string
    {
        return str_repeat('-', 42)."\n";
    }
}
