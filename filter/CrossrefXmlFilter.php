<?php

/**
 * @file plugins/generic/crossref/filter/CrossrefXmlFilter.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefXmlFilter
 *
 * @brief Class that converts a publication to a Crossref XML document.
 */

namespace APP\plugins\generic\crossref\filter;

use APP\author\Author;
use APP\core\Application;
use APP\facades\Repo;
use APP\monograph\Chapter;
use APP\plugins\generic\crossref\CrossrefExportDeployment;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use DOMException;
use Exception;
use PKP\core\PKPApplication;
use PKP\affiliation\Affiliation;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\filter\FilterGroup;
use PKP\i18n\LocaleConversion;
use PKP\plugins\importexport\native\filter\NativeExportFilter;
use PKP\xslt\XMLTypeDescription;
use PKP\db\DAORegistry;

class CrossrefXmlFilter extends NativeExportFilter
{
    // Maximum lengths in the Crossref 5.4.0 schema
    public const SURNAME_MAX_LENGTH = 60;
    public const GIVEN_NAME_MAX_LENGTH = 60;
    public const INSTITUTION_NAME_MAX_LENGTH = 1024;

    /**
     * Constructor
     *
     * @param FilterGroup $filterGroup
     */
    public function __construct($filterGroup)
    {
        $this->setDisplayName('Crossref XML export');
        parent::__construct($filterGroup);
    }

    /**
     * @copydoc NativeExportFilter::supports()
     *
     * The output is validated against the plugin's own copy of the Crossref schema
     * (CrossrefExportDeployment::getSchemaFile()), not against the schema URL of the
     * filter's output type: core would fetch the schema and everything it imports from
     * crossref.org and w3.org on every export and deposit, and a slow or throttled fetch
     * would fail the validation of a valid deposit.
     */
    public function supports(&$input, &$output): bool
    {
        $outputType = $this->getOutputType();
        if ($outputType instanceof XMLTypeDescription) {
            $outputType->setValidationStrategy(XMLTypeDescription::XML_TYPE_DESCRIPTION_VALIDATE_NONE);
        }
        $supported = parent::supports($input, $output);
        if (!$supported || $output === null || $this->getNoValidation()) {
            return $supported;
        }

        $xmlDom = $output;
        if (is_string($output)) {
            $xmlDom = new DOMDocument('1.0', 'utf-8');
            $xmlDom->loadXML($output);
        }
        libxml_use_internal_errors(true);
        if (!$xmlDom->schemaValidate(CrossrefExportDeployment::getSchemaFile())) {
            error_log(new Exception("XML validation failed with:\n" . print_r(libxml_get_errors(), true)));
            return false;
        }
        return true;
    }

    //
    // Implement template methods from Filter
    //
    /**
     * @param mixed $input
     *
     * @return DOMDocument
     * @throws DOMException
     * @see Filter::process()
     */
    public function &process(&$pubObjects)
    {
        // Create the XML document
        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;
        /** @var CrossrefExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();

        // Create the root node
        $rootNode = $this->createRootNode($doc);
        $doc->appendChild($rootNode);

        // Create and append the 'head' node and all parts inside it
        $rootNode->appendChild($this->createHeadNode($doc));

        // Create and append the 'body' node, that contains everything
        $bodyNode = $doc->createElementNS($deployment->getNamespace(), 'body');
        $rootNode->appendChild($bodyNode);

        foreach ($pubObjects as $pubObject) {
            if (!$pubObject instanceof Submission) {
                throw new Exception('Expected instance of Submission.');
            }
            $bodyNode->appendChild($this->createBookNode($doc, $pubObject));
        }

        return $doc;
    }

    //
    // Conversion functions
    //

    /**
     * Create and return the Crossref root node 'doi_batch'
     *
     * @param DOMDocument $doc
     *
     * @return DOMElement
     */
    public function createRootNode(DOMDocument $doc): DOMElement
    {
        /** @var CrossrefExportDeployment $deployment */		
        $deployment = $this->getDeployment();
        $rootNode = $doc->createElementNS($deployment->getNamespace(), $deployment->getRootElementName());
		$rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', $deployment->getXmlSchemaInstance());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:jats', $deployment->getJATSNamespace());
		$rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ai', $deployment->getAINamespace());
		$rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:rel', $deployment->getRELNamespace());
        $rootNode->setAttribute('version', $deployment->getXmlSchemaVersion());
        $rootNode->setAttribute('xsi:schemaLocation', $deployment->getNamespace() . ' ' . $deployment->getSchemaFilename());
        return $rootNode;
    }


    /**
     * Create and return the Crossref head node 'head'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */
    public function createHeadNode($doc)
    {
        /** @var CrossrefExportDeployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $plugin = $deployment->getPlugin();
        
        $headNode = $doc->createElementNS($deployment->getNamespace(), 'head');
        $headNode->appendChild($node = $this->createTextElement($doc, 'doi_batch_id', $context->getData('acronym', $context->getPrimaryLocale()) . '_' . time()));
        $timestampNode = $this->createTextElement($doc, 'timestamp', date('YmdHisv'));
        $headNode->appendChild($timestampNode);
        
        $depositorNode = $doc->createElementNS($deployment->getNamespace(), 'depositor');
        $depositorName = $plugin->getSetting($context->getId(), 'depositorName');
        if (empty($depositorName)) {
            $depositorName = $context->getData('supportName');
        }
        $depositorEmail = $plugin->getSetting($context->getId(), 'depositorEmail');
        if (empty($depositorEmail)) {
            $depositorEmail = $context->getData('supportEmail');
        }

        $depositorNode->appendChild($node = $this->createTextElement($doc, 'depositor_name', $depositorName));
        $depositorNode->appendChild($node = $this->createTextElement($doc, 'email_address', $depositorEmail));
        $headNode->appendChild($depositorNode);
        $publisherName = $context->getLocalizedData('name', $context->getPrimaryLocale());
        $headNode->appendChild($node = $this->createTextElement($doc, 'registrant', $publisherName));
        return $headNode;
    }

    /**
     * Create and return the Crossref book node 'edited_book' or 'monograph'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */
	function createBookNode($doc, $submission) {
        /** @var CrossrefExportDeployment */
        $deployment = $this->getDeployment();

        $type = ($submission->getData('workType') == Submission::WORK_TYPE_EDITED_VOLUME) ? 'edited_book' : 'monograph';
        $publication = $submission->getCurrentPublication();

        $bookNode = $doc->createElementNS($deployment->getNamespace(), 'book');

		$bookNode->setAttribute('book_type', $type);
		$bookNode->appendChild($this->createBookMetadataNode($doc, $submission, $publication));

        $submissionFiles = Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$publication->getData('submissionId')])
            ->getMany();

		$chapters = $publication->getData('chapters');
		foreach ($chapters as $chapter) {
			if ($chapter->getDoi()) {
                $bookNode->appendChild($this->createContentItemNode($doc, $submission, $publication, $chapter, $submissionFiles));
			}            
		}
		return $bookNode;
	}

    /**
     * Create and return the Crossref book metadata node 'book_series_metadata' or 'book_metadata'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */
	function createBookMetadataNode($doc, $submission, $publication) {
        /** @var CrossrefExportDeployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
		$locale = $publication->getData('locale');
        $series = null;

		// If the book is part of series use book_series_metadata else use book_metadata
		// Consider adding book_set_metadata option in cases where a series does not have an ISSN
        if ($seriesId = $publication->getData('seriesId')) {
            $series = Repo::section()->get($seriesId, $submission->getData('contextId'));
        }

		if ($series && ($series->getOnlineISSN() || $series->getPrintISSN())){
			$bookMetadataNodeType = 'book_series_metadata';
		} else{
			$bookMetadataNodeType = 'book_metadata';
		}

		$bookMetadataNode = $doc->createElementNS($deployment->getNamespace(), $bookMetadataNodeType);
		$this->setLanguageAttribute($bookMetadataNode, $locale);

		// If a series and the series has ISSN, add series metadata
		if ($series && ($series->getOnlineISSN() || $series->getPrintISSN())) {
			$bookMetadataNode->appendChild($this->createSeriesMetadataNode($doc, $series));
		}

		// Contributors: editors and authors
		if ($authors = $publication->getData('authors')) {
            // For an edited volume only the volume editors are listed at book level,
            // the chapter authors are listed in their chapters
            if ($submission->getData('workType') == Submission::WORK_TYPE_EDITED_VOLUME) {
                $volumeEditors = [];
                foreach ($authors as $author) {
                    if ($author->getData('isVolumeEditor')) {
                        $volumeEditors[] = $author;
                    }
                }
                if (!empty($volumeEditors)) {
                    $authors = $volumeEditors;
                }
            }
            if ($contributorsNode = $this->createContributorsNode($doc, $authors, $locale)) {
                $bookMetadataNode->appendChild($contributorsNode);
            }
		}

		// Book title, with its prefix ("The", "Le") and as plain text. A title without the prefix
		// does not match the title Crossref already has for the ISBN and the deposit is refused.
		$titleLocale = null;
		$title = $this->plainText($publication->getLocalizedData('title', $locale, $titleLocale));
		if ($titleLocale && ($prefix = $this->plainText($publication->getData('prefix', $titleLocale)))) {
			$title = $prefix . ' ' . $title;
		}
		$titlesNode = $doc->createElementNS($deployment->getNamespace(), "titles");
		$titlesNode->appendChild($node = $this->createTextElement($doc, 'title', $title));
		if ($titleLocale && ($subtitle = $this->plainText($publication->getData('subtitle', $titleLocale)))){
			$titlesNode->appendChild($node = $this->createTextElement($doc, 'subtitle', $subtitle));
		}
		$bookMetadataNode->appendChild($titlesNode);

		// Abstracts
		$this->appendAbstractNodes($doc, $bookMetadataNode, $publication->getData('abstract'));

		// Book publication date. Left out when the book has no publication date:
		// the date is required, so the XML does not validate and is not deposited.
		if ($publicationDateNode = $this->createPublicationDateNode($doc, $publication->getData('datePublished'))) {
			$bookMetadataNode->appendChild($publicationDateNode);
		}

		// ISBN
		$publicationFormats = $publication->getData('publicationFormats');
		$noIsbn = true;
		foreach ($publicationFormats as $publicationFormat) {
			$identificationCodes = $publicationFormat->getIdentificationCodes();
			while ($identificationCode = $identificationCodes->next()) {
				if ($identificationCode->getCode() == "02" || $identificationCode->getCode() == "15") {
					// 02 and 15: ONIX codes for ISBN-10 or ISBN-13
					$isbn = $this->cleanIsbn((string) $identificationCode->getValue());
					if ($isbn === null) {
						continue;
					}
					$isbnNode = $this->createTextElement($doc, 'isbn', $isbn);
					$isbnNode->setAttribute('media_type', $publicationFormat->getPhysicalFormat() ? 'print' : 'electronic');
					$bookMetadataNode->appendChild($isbnNode);
					$noIsbn = false;
				}
			}
		}
		if ($noIsbn){
			$noIsbnNode = $doc->createElementNS($deployment->getNamespace(), 'noisbn');
			$noIsbnNode->setAttribute('reason', 'archive_volume'); // Consider OMP book setting for noisbn?
			$bookMetadataNode->appendChild($noIsbnNode);
		}

		// Book publisher
		$publisherNode = $doc->createElementNS($deployment->getNamespace(), 'publisher');
		$publisherNode->appendChild($this->createTextElement($doc, 'publisher_name', $context->getData('publisher')));
        if (($location = trim((string) $context->getSetting('location'))) !== '') {
            $publisherNode->appendChild($this->createTextElement($doc, 'publisher_place', $location));
        }
		$bookMetadataNode->appendChild($publisherNode);

		// License
		if ($licenseNode = $this->createLicenseNode($doc, $publication->getData('licenseUrl'))) {
			$bookMetadataNode->appendChild($licenseNode);
		}

		// DOI data. Always written: Crossref requires a DOI for the book when chapters have DOIs,
		// so a book without a DOI gives an empty <doi>, fails the schema and is not deposited.
		$request = Application::get()->getRequest();
		$dispatcher = $this->_getDispatcher($request);
		$url = $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'catalog', 'book', [$submission->getBestId()], null, null, false, '');
		$doiDataNode = $doc->createElementNS($deployment->getNamespace(), "doi_data");
		$doiDataNode->appendChild($this->createTextElement($doc, 'doi', $publication->getDoi()));
		$doiDataNode->appendChild($this->createTextElement($doc, 'resource', $url));
		$bookMetadataNode->appendChild($doiDataNode);

        //Citations
        // citationsRaw is a Stringable object, so check the string value
        if (trim((string) $publication->getData('citationsRaw')) !== '' && ($citationsNode = $this->createCitationsNode($doc, $publication))) {
            $bookMetadataNode->appendChild($citationsNode);
        }

		return $bookMetadataNode;
	}

    /**
     * Create and return the Crossref book series metadata node 'series_metadata'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */    
	function createSeriesMetadataNode($doc, $series) {
            $deployment = $this->getDeployment();
            $context = $deployment->getContext();

			$seriesMetadataNode = $doc->createElementNS($deployment->getNamespace(), 'series_metadata');

			// Series title
			$titlesNode = $doc->createElementNS($deployment->getNamespace(), "titles");

			// Always use press primary locale for series title, because only one series title translation can be attached to an ISSN in Crossref registry!
			$titlesNode->appendChild($this->createTextElement($doc, 'title', $series->getData('title', $context->getPrimaryLocale())));
			$seriesMetadataNode->appendChild($titlesNode);

			// Series ISSNs: Crossref accepts both, so send whichever are set
			$hasIssn = false;
			foreach (['electronic' => $series->getOnlineISSN(), 'print' => $series->getPrintISSN()] as $mediaType => $issn) {
				if (($issn = trim((string) $issn)) !== '') {
					$issnNode = $this->createTextElement($doc, 'issn', $issn);
					$issnNode->setAttribute('media_type', $mediaType);
					$seriesMetadataNode->appendChild($issnNode);
					$hasIssn = true;
				}
			}
			if (!$hasIssn) {
				throw new \Exception("Series has no ISSN!");
			}

		return $seriesMetadataNode;
	}

    /**
     * Create and return the Crossref book chapter node 'content_item'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */        
	function createContentItemNode($doc, $submission, $publication, $chapter, $submissionFiles) {
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
		$locale = $publication->getData('locale');

		$contentItemNode = $doc->createElementNS($deployment->getNamespace(), 'content_item');
		$this->setLanguageAttribute($contentItemNode, $locale);
		$contentItemNode->setAttribute('component_type', 'chapter');

        $chapterFilesExist = false;
        foreach ($submissionFiles as $submissionFile) { /** @var SubmissionFile $submissionFile */
            if ($submissionFile->getData('chapterId') == $chapter->getId()) {
                $chapterFilesExist = true;
            }
        }

		if ($chapterFilesExist) {
			$contentItemNode->setAttribute('publication_type', 'full_text');
		} elseif ($chapter->getLocalizedData('abstract', $locale)) {
			$contentItemNode->setAttribute('publication_type', 'abstract_only');
		} else {
			$contentItemNode->setAttribute('publication_type', 'bibliographic_record');
		}

		// Chapter authors        
        if ($chapter->getAuthors()) {
            if ($contributorsNode = $this->createContributorsNode($doc, $chapter->getAuthors(), $locale, true)) {
                $contentItemNode->appendChild($contributorsNode);
            }
        }

		// Chapter title
		$titlesNode = $doc->createElementNS($deployment->getNamespace(), "titles");
		$titlesNode->appendChild($node = $this->createTextElement($doc, 'title', $chapter->getLocalizedData('title', $locale)));
		if ($subtitle = $chapter->getLocalizedData('subtitle', $locale)){
			$titlesNode->appendChild($node = $this->createTextElement($doc, 'subtitle', $subtitle));
		}
		$contentItemNode->appendChild($titlesNode);

		// Abstracts
		$this->appendAbstractNodes($doc, $contentItemNode, $chapter->getData('abstract'));

		// Date published (optional for a chapter: left out when the book has no date)
		if ($publicationDateNode = $this->createPublicationDateNode($doc, $publication->getData('datePublished'))) {
			$contentItemNode->appendChild($publicationDateNode);
		}

		// Pages
		if ($pagesNode = $this->createPagesNode($doc, (string) $chapter->getPages())) {
			$contentItemNode->appendChild($pagesNode);
		}

		// License: the chapter's own license, else the book's
		if ($licenseNode = $this->createLicenseNode($doc, $chapter->getLicenseUrl() ?: $publication->getData('licenseUrl'))) {
			$contentItemNode->appendChild($licenseNode);
		}

		// DOI data
        $request = Application::get()->getRequest();
        $dispatcher = $this->_getDispatcher($request);
        $doi = $chapter->getDoi();
        
        $url = $dispatcher->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            $context->getPath(),
            'catalog',
            'book',
            $chapter->isPageEnabled() == 1
                ? [$submission->getBestId(), 'chapter', $chapter->getId()]
                : [$submission->getBestId()],
            null,
            null,
            false,
            ''
        );

        $doiDataNode = $doc->createElementNS($deployment->getNamespace(), "doi_data");
		$doiDataNode->appendChild($this->createTextElement($doc, 'doi', $doi));
		$doiDataNode->appendChild($this->createTextElement($doc, 'resource', $url));
		$contentItemNode->appendChild($doiDataNode);

		return $contentItemNode;
	}

    /**
     * Create and return the Crossref book or chapter contributors node 'contributors'.
     *
     * @param \DOMDocument $doc
     *
     * @return \DOMElement
     */        
	function createContributorsNode($doc, $authors, $locale, $isChapter = false) {
        /** @var CrossrefExportDeployment */
        $deployment = $this->getDeployment();

		$contributorsNode = $doc->createElementNS($deployment->getNamespace(), 'contributors');

		$isFirst = true;
		foreach ($authors as $author) {
            $familyNames = (array) $author->getFamilyName(null);
			$givenNames = (array) $author->getGivenName(null);
            // Take the given and family name from one language, so that names of different languages are not mixed
            // and the result does not depend on the interface language of the user who deposits
            $nameLocale = $this->getNameLocale($givenNames, $familyNames, $locale);
            if ($nameLocale === null) {
                continue;
            }
            $givenName = $this->cleanName($givenNames[$nameLocale] ?? null);
            $familyName = $this->cleanName($familyNames[$nameLocale] ?? null);

            // Crossref requires a surname: if only a given name is available, use it as the surname
            if ($familyName === '') {
                $familyName = $givenName;
                $givenName = '';
            }
            if ($familyName === '') {
                continue;
            }

			$personNameNode = $doc->createElementNS($deployment->getNamespace(), 'person_name');

			if ($isChapter || !$author->getData('isVolumeEditor')) {
				$personNameNode->setAttribute('contributor_role', 'author');
			} else {
				$personNameNode->setAttribute('contributor_role', 'editor');
			}

			if ($isFirst) {
				$personNameNode->setAttribute('sequence', 'first');
			} else {
				$personNameNode->setAttribute('sequence', 'additional');
			}
			
			$this->setLanguageAttribute($personNameNode, $nameLocale);

			if ($givenName !== '') {
				$personNameNode->appendChild($node = $this->createTextElement($doc, 'given_name', mb_substr($givenName, 0, self::GIVEN_NAME_MAX_LENGTH)));
			}
			$personNameNode->appendChild($node = $this->createTextElement($doc, 'surname', mb_substr($familyName, 0, self::SURNAME_MAX_LENGTH)));

            // Affiliations, with their ROR IDs
            $affiliationsNode = null;
            foreach ($author->getAffiliations() as $affiliation) {
                $institutionName = $this->getAffiliationName($affiliation, [$locale, $nameLocale]);
                if ($institutionName === '') {
                    continue;
                }
                $affiliationsNode ??= $doc->createElementNS($deployment->getNamespace(), 'affiliations');
                $institutionNode = $doc->createElementNS($deployment->getNamespace(), 'institution');
                $institutionNode->appendChild($this->createTextElement($doc, 'institution_name', mb_substr($institutionName, 0, self::INSTITUTION_NAME_MAX_LENGTH)));
                if ($rorId = trim((string) $affiliation->getRor())) {
                    $institutionIdNode = $this->createTextElement($doc, 'institution_id', $rorId);
                    $institutionIdNode->setAttribute('type', 'ror');
                    $institutionNode->appendChild($institutionIdNode);
                }
                $affiliationsNode->appendChild($institutionNode);
            }
            if ($affiliationsNode !== null) {
                $personNameNode->appendChild($affiliationsNode);
            }
			if ($orcid = $this->getDepositableOrcid($author)) {
				$orcidNode = $this->createTextElement($doc, 'ORCID', $orcid);
				$orcidNode->setAttribute('authenticated', $author->getData('orcidIsVerified') ? 'true' : 'false');
				$personNameNode->appendChild($orcidNode);
			}

			$altNameNode = null;
            $hasAltName = false;
			foreach (array_unique(array_merge(array_keys($givenNames), array_keys($familyNames))) as $otherLocale) {
				if ($otherLocale == $nameLocale) {
					continue;
				}
				$otherGivenName = $this->cleanName($givenNames[$otherLocale] ?? null);
				$otherFamilyName = $this->cleanName($familyNames[$otherLocale] ?? null);
				if ($otherFamilyName === '') {
					$otherFamilyName = $otherGivenName;
					$otherGivenName = '';
				}
				// Skip names that are empty or the same as the main name
				if ($otherFamilyName === '' || ($otherFamilyName === $familyName && $otherGivenName === $givenName)) {
					continue;
				}

				if (!$hasAltName) {
					$altNameNode = $doc->createElementNS($deployment->getNamespace(), 'alt-name');
					$hasAltName = true;
				}

				$nameNode = $doc->createElementNS($deployment->getNamespace(), 'name');
				$this->setLanguageAttribute($nameNode, $otherLocale);
				$nameNode->appendChild($node = $this->createTextElement($doc, 'surname', mb_substr($otherFamilyName, 0, self::SURNAME_MAX_LENGTH)));
				if ($otherGivenName !== '') {
					$nameNode->appendChild($node = $this->createTextElement($doc, 'given_name', mb_substr($otherGivenName, 0, self::GIVEN_NAME_MAX_LENGTH)));
				}

				$altNameNode->appendChild($nameNode);
			}

			if ($hasAltName && $altNameNode) {
				$personNameNode->appendChild($altNameNode);
			}

			$contributorsNode->appendChild($personNameNode);
			$isFirst = false;
		}

        if (!$contributorsNode->hasChildNodes()) {
            return null;
        }

		return $contributorsNode;
	}

    /**
     * Choose the language to take a contributor's main name from, or null if the contributor has no name.
     * Order: the book's language, the press's primary language, then the other languages as stored.
     * A language with a family name is preferred over one with a given name only,
     * so that a full name in another language wins over a single name.
     */
    protected function getNameLocale(array $givenNames, array $familyNames, string $locale): ?string
    {
        $locales = array_unique(array_merge(
            [$locale, $this->getDeployment()->getContext()->getPrimaryLocale()],
            array_keys($familyNames),
            array_keys($givenNames)
        ));
        foreach ($locales as $candidate) {
            if ($this->cleanName($familyNames[$candidate] ?? null) !== '') {
                return $candidate;
            }
        }
        foreach ($locales as $candidate) {
            if ($this->cleanName($givenNames[$candidate] ?? null) !== '') {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Get the name of an affiliation: in the first of the given languages that has one,
     * then the press's primary language, then any language. Empty string if there is none.
     * An affiliation with a ROR ID takes its name from the ROR record.
     */
    protected function getAffiliationName(Affiliation $affiliation, array $locales): string
    {
        if ($affiliation->getRor() && ($rorName = trim((string) $affiliation->getLocalizedName($locales[0])))) {
            return $rorName;
        }
        $names = array_filter(
            array_map(fn ($value) => trim((string) $value), (array) $affiliation->getName(null)),
            fn ($value) => $value !== ''
        );
        $locales[] = $this->getDeployment()->getContext()->getPrimaryLocale();
        foreach ($locales as $candidate) {
            if (isset($names[$candidate])) {
                return $names[$candidate];
            }
        }
        return (string) (reset($names) ?: '');
    }

    /**
     * Create and return the Crossref citations node 'citation_list'.
     * This includes all raw citations entered in the metadata of the publication.
     * 
     * If parsed citations are available in the database, they will be used.
     * Otherwise, the method will fall back to using the raw citation text stored
     * in the 'citationsRaw' field of the publication.
     *
     * Each citation will be added as an individual 'citation' element
     * containing an 'unstructured_citation' node.
     *
     * @param \DOMDocument $doc The DOM document used to create XML nodes.
     * @param \APP\publication\Publication $publication The publication object containing citation data.
     *
     * @return \DOMElement|null The 'citation_list' element to be added to the XML, or null if an error occurs.
     */
    function createCitationsNode($doc, $publication)
    {
        $deployment = $this->getDeployment();
        $citationsNode = $doc->createElementNS($deployment->getNamespace(), 'citation_list');
        $citationDao = DAORegistry::getDAO('CitationDAO'); /* @var $citationDao CitationDAO */
        $parsedCitations = $citationDao->getByPublicationId($publication->getId())->toArray();

        $citationList = [];
        if ($parsedCitations) {
            foreach ($parsedCitations as $citation) {
                $citationList[] = $citation->getData('rawCitation');
            }
        } else {
            $citationList = explode("\n", (string) $publication->getData('citationsRaw'));
        }

        $key = 0;
        foreach ($citationList as $citation) {
            // Plain text: no strip_tags(), it would remove URLs written as <https://...>
            $citation = trim((string) $citation);
            if ($citation === '') {
                continue;
            }
            $citationNode = $doc->createElementNS($deployment->getNamespace(), 'citation');
            $citationNode->setAttribute('key', 'ref' . (++$key));
            $citationNode->appendChild($this->createTextElement($doc, 'unstructured_citation', $citation));
            $citationsNode->appendChild($citationNode);
        }

        return $citationsNode->hasChildNodes() ? $citationsNode : null;
    }

    //
    // Helper functions
    //

    /**
     * Helper to ensure dispatcher is available even when called from CLI tools
     *
     */
    protected function _getDispatcher(\APP\core\Request $request): \PKP\core\Dispatcher
    {
        $dispatcher = $request->getDispatcher();
        if ($dispatcher === null) {
            $dispatcher = Application::get()->getDispatcher();
        }

        return $dispatcher;
    }

    /**
     * Create an element in the Crossref namespace with the value as a text node.
     * DOMDocument::createElementNS() reads "&" in its value as the start of an entity,
     * and the value is lost without an error; a text node keeps the value as it is.
     */
    protected function createTextElement(DOMDocument $doc, string $name, $value): DOMElement
    {
        $node = $doc->createElementNS($this->getDeployment()->getNamespace(), $name);
        $node->appendChild($doc->createTextNode(trim((string) ($value ?? ''))));
        return $node;
    }

    /**
     * Set the 'language' attribute to the two-letter ISO 639-1 code of a locale.
     * getIso1FromLocale() returns null for a locale it does not know (e.g. sr@latin in 3.5),
     * so fall back to the language part of the locale. The attribute is optional and is
     * left out when there is no two-letter code, as an empty value is a schema error.
     */
    protected function setLanguageAttribute(DOMElement $node, ?string $locale): void
    {
        $language = $locale ? (LocaleConversion::getIso1FromLocale($locale) ?: \Locale::getPrimaryLanguage($locale)) : null;
        if ($language && preg_match('/^[a-z]{2}$/', $language)) {
            $node->setAttribute('language', $language);
        }
    }

    /**
     * Clean an ISBN as editors type it into the form that Crossref accepts,
     * or return null when it is not an ISBN.
     * Removes an "ISBN", "ISBN-13:" etc. prefix and text after the number, such as "(pdf)",
     * and keeps the hyphens and spaces. The value must have 10 or 13 digits
     * (an ISBN-10 may end in X). The check digit is not verified.
     */
    protected function cleanIsbn(string $value): ?string
    {
        $value = preg_replace('/^\s*ISBN(?:[\s-]?1[03])?\s*:?\s*/i', '', $value);
        if (!preg_match('/\d[\d\s\-]*[\dXx]?/', $value, $matches)) {
            return null;
        }
        $isbn = strtoupper(trim(preg_replace('/\s+/', ' ', $matches[0]), ' -'));
        $digits = preg_replace('/[^\dX]/', '', $isbn);
        if (!preg_match('/^(\d{9}[\dX]|97[89]\d{10})$/', $digits)) {
            return null;
        }
        // Crossref allows at most 17 characters, e.g. 978-952-7123-45-6
        if (strlen($isbn) > 17) {
            return $digits;
        }
        return $isbn;
    }

    /**
     * Append a 'jats:abstract' node for each abstract language. Abstracts may contain HTML.
     *
     * @param ?array $abstracts Abstracts keyed by locale
     */
    protected function appendAbstractNodes(DOMDocument $doc, DOMElement $parentNode, $abstracts): void
    {
        $deployment = $this->getDeployment();
        foreach ((array) ($abstracts ?? []) as $abstractLocale => $abstract) {
            $text = $this->plainText($abstract);
            if ($text === '') {
                continue;
            }
            $abstractNode = $doc->createElementNS($deployment->getJATSNamespace(), 'jats:abstract');
            $abstractNode->setAttributeNS($deployment->getXMLNamespace(), 'xml:lang', LocaleConversion::toBcp47($abstractLocale));
            $pNode = $doc->createElementNS($deployment->getJATSNamespace(), 'jats:p');
            $pNode->appendChild($doc->createTextNode($text));
            $abstractNode->appendChild($pNode);
            $parentNode->appendChild($abstractNode);
        }
    }

    /**
     * Create the online 'publication_date' node, or null if there is no date.
     */
    protected function createPublicationDateNode(DOMDocument $doc, $datePublished): ?DOMElement
    {
        if (empty($datePublished) || ($time = strtotime($datePublished)) === false) {
            return null;
        }
        $node = $doc->createElementNS($this->getDeployment()->getNamespace(), 'publication_date');
        $node->setAttribute('media_type', 'online');
        $node->appendChild($this->createTextElement($doc, 'month', date('m', $time)));
        $node->appendChild($this->createTextElement($doc, 'day', date('d', $time)));
        $node->appendChild($this->createTextElement($doc, 'year', date('Y', $time)));
        return $node;
    }

    /**
     * Create the 'ai:program' node with the license URL, or null if there is no license.
     */
    protected function createLicenseNode(DOMDocument $doc, $licenseUrl): ?DOMElement
    {
        if (($licenseUrl = trim((string) ($licenseUrl ?? ''))) === '') {
            return null;
        }
        $deployment = $this->getDeployment();
        $licenseNode = $doc->createElementNS($deployment->getAINamespace(), 'ai:program');
        $licenseNode->setAttribute('name', 'AccessIndicators');
        $licenseRefNode = $doc->createElementNS($deployment->getAINamespace(), 'ai:license_ref');
        $licenseRefNode->appendChild($doc->createTextNode($licenseUrl));
        $licenseNode->appendChild($licenseRefNode);
        return $licenseNode;
    }

    /**
     * Create the 'pages' node from a page string, or null if it cannot be expressed.
     * As in the OJS Crossref plugin: the first range goes to first_page/last_page, the other
     * ranges to other_pages; Crossref accepts no punctuation in first_page or last_page.
     */
    protected function createPagesNode(DOMDocument $doc, string $pages): ?DOMElement
    {
        $pageArray = $this->getPageArray($pages);
        if (empty($pageArray)) {
            return null;
        }
        $firstRange = array_shift($pageArray);
        $firstPage = (string) array_shift($firstRange);
        $lastPage = count($firstRange) ? (string) array_shift($firstRange) : '';
        if ($firstPage === '' || preg_match('/[^[:alnum:]]/', $firstPage) || preg_match('/[^[:alnum:]]/', $lastPage)) {
            return null;
        }
        $pagesNode = $doc->createElementNS($this->getDeployment()->getNamespace(), 'pages');
        $pagesNode->appendChild($this->createTextElement($doc, 'first_page', $firstPage));
        if ($lastPage !== '') {
            $pagesNode->appendChild($this->createTextElement($doc, 'last_page', $lastPage));
        }
        $otherPages = implode(',', array_map(fn (array $range) => implode('-', $range), $pageArray));
        if ($otherPages !== '') {
            $pagesNode->appendChild($this->createTextElement($doc, 'other_pages', $otherPages));
        }
        return $pagesNode;
    }

    /**
     * Split a page string into ranges, as PKPPublication::getPageArray() does for OJS articles
     * (OMP chapters do not have the method). E.g. "pp. 10–20, 30" => [['10', '20'], ['30']].
     */
    protected function getPageArray(string $pages): array
    {
        // Strip any leading word, but not a leading roman numeral
        if (preg_match('/^[[:alpha:]]+\W/', $pages) && !preg_match('/^[MDCLXVUI]+\W/i', $pages)) {
            $pages = preg_replace('/^[[:alpha:]]+[:.]?/', '', $pages);
        }
        $pages = trim($pages);
        if ($pages === '') {
            return [];
        }
        $pageArray = [];
        foreach (explode(',', $pages) as $range) {
            // hyphens, double hyphens or en dashes indicate range spans
            $pageArray[] = array_map('trim', explode('-', str_replace(['--', '–'], '-', $range), 2));
        }
        return $pageArray;
    }

    /**
     * Return the ORCID iD of an author if it is valid for Crossref, otherwise null.
     * An iD that does not match the schema would make Crossref refuse the whole deposit.
     */
    protected function getDepositableOrcid($author): ?string
    {
        $orcid = trim((string) $author->getData('orcid'));
        return preg_match('#^https?://orcid\.org/\d{4}-\d{4}-\d{4}-\d{3}[\dX]$#', $orcid) ? $orcid : null;
    }

    /**
     * Trim a name. A name made of blanks is returned as an empty string.
     */
    protected function cleanName($value): string
    {
        return trim((string) ($value ?? ''));
    }

    /**
     * Convert a value that may contain HTML markup and entities to plain text.
     */
    protected function plainText($value): string
    {
        return trim(html_entity_decode(strip_tags((string) ($value ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    function xmlEscape($value): string {
        return htmlspecialchars(trim((string) ($value ?? '')), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
