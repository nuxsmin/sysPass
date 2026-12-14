<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace SP\Domain\Import\Services;

use CallbackFilterIterator;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use Exception;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Account\Models\Account;
use SP\Domain\Category\Models\Category;
use SP\Domain\Client\Models\Client;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Common\Providers\XmlIntegrity;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Domain\Import\Ports\ItemsImportService;
use SP\Domain\Tag\Models\Tag;
use function SP\__u;

/**
 * Import assets from a sysPass exported XML file
 */
final class SyspassImport extends XmlImportBase implements ItemsImportService
{
    /**
     * Iniciar la importación desde sysPass.
     *
     * @param ImportParamsDto $importParams
     * @return ItemsImportService
     * @throws ImportException
     */
    public function doImport(ImportParamsDto $importParams): ItemsImportService
    {
        try {
            $this->eventDispatcher->notify(
                'run.import.syspass',
                new Event($this, EventMessage::build()->addDescription(__u('sysPass XML Import')))
            );

            $this->version = $this->getXmlVersion();

            $protectedLegacyAccounts = null;
            if ($this->detectEncrypted()) {
                if ($importParams->getPassword() === '') {
                    throw ImportException::error(__u('Encryption password not set'));
                }

                $protectedLegacyAccounts = $this->processEncrypted($importParams);
            }

            $this->checkIntegrity($importParams);
            $this->processCategories();
            $this->processClients();
            $this->processTags();
            $this->processAccounts($importParams, $protectedLegacyAccounts);

            return $this;
        } catch (ImportException $e) {
            throw $e;
        } catch (Exception $e) {
            throw ImportException::from($e);
        }
    }

    /**
     * Obtener la versión del XML
     */
    private function getXmlVersion(): int
    {
        return (int)Version::versionToInteger(
            (new DOMXPath($this->document))->query('/Root/Meta/Version')->item(0)?->nodeValue ?? 0
        );
    }

    /**
     * Verificar si existen datos encriptados
     */
    private function detectEncrypted(): bool
    {
        return $this->document->getElementsByTagName('Encrypted')->length > 0;
    }

    /**
     * Procesar los datos encriptados y añadirlos al árbol DOM desencriptados
     *
     * @throws ImportException
     */
    private function processEncrypted(ImportParamsDto $importParams): ?DOMElement
    {
        $envelope = $this->document->getElementsByTagName('Encrypted')->item(0);
        $hash = $envelope?->getAttribute('hash');

        if (!empty($hash) && !$this->hashService->checkHashKey($importParams->getPassword(), $hash)) {
            throw ImportException::error(__u('Wrong encryption password'));
        }

        $protectedLegacyAccounts = null;
        /** @var DOMElement $node */
        foreach ($this->document->getElementsByTagName('Data') as $node) {
            try {
                if ($this->version >= 2100 && $this->version <= 3100) {
                    $encryptedNodeValue = base64_decode($node->nodeValue);
                } elseif ($this->version >= 3200) {
                    $encryptedNodeValue = $node->nodeValue;

                    // Released 3.2.x exporters wrap the hexadecimal ciphertext in base64.
                    if ($this->version < 3300 && !ctype_xdigit($encryptedNodeValue)) {
                        $encryptedNodeValue = base64_decode($encryptedNodeValue, true) ?: $encryptedNodeValue;
                    }
                } else {
                    throw ImportException::error(__u('The file was exported with an old sysPass version (<= 2.10).'));
                }

                $xmlDecrypted = $this->crypt->decrypt(
                    $encryptedNodeValue,
                    $node->getAttribute('key'),
                    $importParams->getPassword()
                );
            } catch (CryptException $e) {
                $this->eventDispatcher->notify('exception', new Event($e));

                continue;
            }

            $document = new DOMDocument();
            $document->preserveWhiteSpace = false;

            if ($document->loadXML($xmlDecrypted) === false) {
                throw ImportException::error(__u('Wrong encryption password'));
            }

            $section = $this->document->importNode($document->documentElement, true);
            $this->document->documentElement->appendChild($section);

            // Version 3.2.11 stores source credentials inside its protected Accounts section.
            if ($this->version === 3211
                && $section instanceof DOMElement
                && $section->tagName === 'Accounts'
                && $envelope->parentNode === $this->document->documentElement
                && $node->parentNode === $envelope
            ) {
                $protectedLegacyAccounts ??= $section;
            }
        }

        // Eliminar los datos encriptados tras desencriptar los mismos
        if ($this->document->getElementsByTagName('Data')->length > 0) {
            $nodeData = $this->document
                ->getElementsByTagName('Encrypted')
                ->item(0);
            $nodeData->parentNode->removeChild($nodeData);
        }

        $this->eventDispatcher->notify(
            'run.import.syspass.process.decryption',
            new Event($this, EventMessage::build()->addDescription(__u('Data unencrypted')))
        );

        return $protectedLegacyAccounts;
    }

    /**
     * Checks XML file's data integrity using the signed hash
     */
    private function checkIntegrity(ImportParamsDto $importParams): void
    {
        $key = $importParams->getPassword() ?? sha1($this->configData->getPasswordSalt());

        if (!XmlIntegrity::checkHash($this->document, $key, $this->hashService)) {
            $this->eventDispatcher->notify(
                'run.import.syspass.process.verify',
                new Event(
                    $this,
                    EventMessage::build()
                        ->addDescription(__u('Error while checking integrity hash'))
                        ->addDescription(
                            __u(
                                'If you are importing an exported file from the same origin, the data could be compromised.'
                            )
                        )
                )
            );
        }
    }

    /**
     * Obtener las categorías y añadirlas a sysPass.
     * @throws ImportException
     */
    private function processCategories(): void
    {
        try {
            foreach ($this->getNodesData('Categories', 'Category') as $category) {
                $nodesIterator = new CallbackFilterIterator(
                    $category->childNodes->getIterator(),
                    static fn(DOMElement $element) => isset($element->tagName)
                );

                $data = ['id' => (int)$category->getAttribute('id')];

                /** @var DOMElement $node */
                foreach ($nodesIterator as $node) {
                    $data[$node->tagName] = $node->nodeValue;
                }

                $this->addCategory(new Category($data));

                $this->eventDispatcher->notify(
                    'run.import.syspass.process.category',
                    new Event(
                        $this,
                        EventMessage::build()
                                    ->addDetail(__u('Category imported'), $data['name'])
                    )
                );
            }
        } catch (Exception $e) {
            $this->eventDispatcher->notify(
                'exception',
                new Event(
                    $e,
                    EventMessage::build()->addDescription(__u('Unable to import categories'))
                )
            );

            throw ImportException::from($e);
        }
    }

    /**
     * @throws ImportException
     */
    private function processClients(): void
    {
        try {
            foreach ($this->getNodesData('Clients', 'Client') as $client) {
                $nodesIterator = new CallbackFilterIterator(
                    $client->childNodes->getIterator(),
                    static fn(DOMElement $element) => isset($element->tagName)
                );

                $data = ['id' => (int)$client->getAttribute('id')];

                /** @var DOMElement $node */
                foreach ($nodesIterator as $node) {
                    $data[$node->tagName] = $node->nodeValue;
                }


                $this->addClient(new Client($data));

                $this->eventDispatcher->notify(
                    'run.import.syspass.process.client',
                    new Event(
                        $this,
                        EventMessage::build()
                                    ->addDetail(__u('Client imported'), $data['name'])
                    )
                );
            }
        } catch (Exception $e) {
            $this->eventDispatcher->notify(
                'exception',
                new Event(
                    $e,
                    EventMessage::build()->addDescription(__u('Unable to import clients'))
                )
            );

            throw ImportException::from($e);
        }
    }

    /**
     * @throws ImportException
     */
    private function processTags(): void
    {
        try {
            foreach ($this->getNodesData('Tags', 'Tag') as $tag) {
                $nodesIterator = new CallbackFilterIterator(
                    $tag->childNodes->getIterator(),
                    static fn(DOMElement $element) => isset($element->tagName)
                );

                $data = ['id' => (int)$tag->getAttribute('id')];

                /** @var DOMElement $node */
                foreach ($nodesIterator as $node) {
                    if ($node->tagName === 'name') {
                        $data['name'] = $node->nodeValue;
                    }
                }

                $this->addTag(new Tag($data));

                $this->eventDispatcher->notify(
                    'run.import.syspass.process.tag',
                    new Event(
                        $this,
                        EventMessage::build()->addDetail(__u('Tag imported'), $data['name'])
                    )
                );
            }
        } catch (Exception $e) {
            $this->eventDispatcher->notify(
                'exception',
                new Event(
                    $e,
                    EventMessage::build()->addDescription(__u('Unable to import tags'))
                )
            );

            throw ImportException::from($e);
        }
    }

    private function processAccounts(ImportParamsDto $importParams, ?DOMElement $protectedLegacyAccounts): void
    {
        foreach ($this->getNodesData('Accounts', 'Account') as $account) {
            $data = [];

            $nodesIterator = new CallbackFilterIterator(
                $account->childNodes->getIterator(),
                static fn(DOMElement $element) => isset($element->tagName)
            );

            /** @var DOMElement $node */
            foreach ($nodesIterator as $node) {
                switch ($node->tagName) {
                    case 'categoryId':
                        $data['categoryId'] =
                            $this->getOrSetCache(self::ITEM_CATEGORY, (int)$node->nodeValue);
                        break;
                    case 'clientId':
                    case 'customerId':
                        $data['clientId'] =
                            $this->getOrSetCache(self::ITEM_CLIENT, (int)$node->nodeValue);
                        break;
                    case 'tags':
                        $data['tags'] = $this->processAccountTags($node->childNodes);
                        break;
                    default:
                        $data[$node->tagName] = $node->nodeValue;
                }
            }

            try {
                $dto = AccountCreateDto::fromModel(new Account($data))->withTags($data['tags']);

                if ($protectedLegacyAccounts !== null && $protectedLegacyAccounts->isSameNode($account->parentNode)) {
                    $dto = $this->decryptLegacyAccount($dto, $importParams->getMasterPassword());
                    $this->addAccount($dto, $importParams);
                } else {
                    $this->addAccount($dto, $importParams, true);
                }

                $this->eventDispatcher->notify(
                    'run.import.syspass.process.account',
                    new Event(
                        $this,
                        EventMessage::build()->addDetail(__u('Account imported'), $data['name'])
                    )
                );
            } catch (ImportException $e) {
                throw $e;
            } catch (Exception $e) {
                $this->eventDispatcher->notify(
                    'exception',
                    new Event(
                        $e,
                        EventMessage::build()->addDescription(__u('Unable to import account'))
                    )
                );

                $this->eventDispatcher->notify('exception', new Event($e));
            }
        }
    }

    private function decryptLegacyAccount(AccountCreateDto $dto, ?string $sourceMasterPassword): AccountCreateDto
    {
        if ($sourceMasterPassword === null || $sourceMasterPassword === '' || empty($dto->key)) {
            throw ImportException::error(__u('Invalid or missing master password'));
        }

        try {
            $password = $this->crypt->decrypt($dto->pass ?? '', $dto->key, $sourceMasterPassword);
        } catch (CryptException $e) {
            // Abort the import transaction if any source credential fails authentication.
            throw ImportException::error(__u('Invalid or missing master password'), previous: $e);
        }

        return $dto->mutate(['pass' => $password, 'key' => '']);
    }

    /**
     * Procesar las etiquetas de la cuenta
     */
    private function processAccountTags(DOMNodeList $nodes): array
    {
        $tags = [];

        $nodesIterator = new CallbackFilterIterator(
            $nodes->getIterator(),
            static fn(DOMElement $element) => isset($element->tagName)
        );

        /** @var DOMElement $node */
        foreach ($nodesIterator as $node) {
            $tags[] = $this->getOrSetCache(self::ITEM_TAG, (int)$node->getAttribute('id'));
        }

        return $tags;
    }
}
