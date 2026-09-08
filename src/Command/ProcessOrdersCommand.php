<?php
/**
 * Payflex - Symfony Console Command for processing pending orders.
 * Preferred over the legacy HTTP cron endpoint on PS8/PS9.
 *
 * Usage:
 *   php bin/console payflex:process-orders [--shop-id=<id>]
 */

namespace PayFlex\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessOrdersCommand extends Command
{
    protected function configure()
    {
        $this
            ->setName('payflex:process-orders')
            ->setDescription('Process pending Payflex orders and validate approved transactions.')
            ->addOption(
                'shop-id',
                null,
                InputOption::VALUE_OPTIONAL,
                'Shop ID to process. If omitted, default shop is used.',
                0
            );
    }

    // Exit codes are returned as plain integers, not Command::SUCCESS / Command::FAILURE:
    // those constants arrived in Symfony 5.1, and PrestaShop 8 bundles Symfony 4.4.
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var \Payflex $payflex */
        $payflex = \Module::getInstanceByName('payflex');

        if (!$payflex || !$payflex->active) {
            $output->writeln('<error>Payflex module is not active or not installed.</error>');
            return 1;
        }

        if ((int) \Configuration::get('PAYFLEX_CRON_MODE') === 1) {
            $output->writeln('<error>Payflex is configured to use the Legacy HTTP URL. Change the Cron Method to "Symfony Console Command" in the module settings to use this command.</error>');
            return 1;
        }

        $idShop = (int) $input->getOption('shop-id');
        // Compatibility fallback for environments where PrestaShop injects --id_shop globally.
        if ($idShop <= 0 && $input->hasOption('id_shop')) {
            $idShop = (int) $input->getOption('id_shop');
        }
        $payflex->cron = true;

        $output->writeln('<info>Processing pending Payflex orders...</info>');
        $total = $payflex->processOrders($idShop);
        $output->writeln(sprintf('<info>Done. %d order(s) processed.</info>', $total));

        return 0;
    }
}
