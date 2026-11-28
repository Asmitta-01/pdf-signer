<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PdfSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;

final class PdfSignController extends AbstractController
{
    private const SESSION_KEY = 'uploaded_pdf';
    private const MAX_UPLOAD_BYTES = 15_000_000;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly PdfSigner $pdfSigner,
        private readonly Filesystem $filesystem,
    ) {}

    #[Route('/', name: 'app_pdf_sign_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('landing/index.html.twig');
    }

    #[Route('/signer', name: 'app_pdf_sign_editor', methods: ['GET'])]
    public function editor(SessionInterface $session): Response
    {
        /** @var array{path: string, originalName: string}|null $uploadedPdf */
        $uploadedPdf = $session->get(self::SESSION_KEY);

        return $this->render('pdf_sign/index.html.twig', [
            'hasUploadedPdf' => $uploadedPdf !== null && is_file($uploadedPdf['path']),
            'originalName' => $uploadedPdf['originalName'] ?? null,
        ]);
    }

    #[Route('/upload', name: 'app_pdf_sign_upload', methods: ['POST'])]
    public function upload(Request $request, SessionInterface $session): Response
    {
        $uploadedFile = $request->files->get('pdfFile');

        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Merci de choisir un fichier PDF.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        if ($uploadedFile->getSize() !== null && $uploadedFile->getSize() > self::MAX_UPLOAD_BYTES) {
            $this->addFlash('error', 'Le fichier depasse la taille maximale de 15 Mo.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $mimeType = $uploadedFile->getMimeType();
        if ($mimeType !== 'application/pdf' && strtolower((string) $uploadedFile->guessExtension()) !== 'pdf') {
            $this->addFlash('error', 'Seuls les fichiers PDF sont acceptes.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $existing = $session->get(self::SESSION_KEY);
        if (is_array($existing) && isset($existing['path']) && is_string($existing['path']) && is_file($existing['path'])) {
            $this->filesystem->remove($existing['path']);
        }

        $storageDirectory = $this->projectDir . '/var/storage/pdfs';
        $this->filesystem->mkdir($storageDirectory);

        $filename = sprintf('%s.pdf', bin2hex(random_bytes(16)));

        try {
            $uploadedFile->move($storageDirectory, $filename);
        } catch (FileException) {
            $this->addFlash('error', 'Impossible denregistrer le fichier.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $session->set(self::SESSION_KEY, [
            'path' => $storageDirectory . '/' . $filename,
            'originalName' => $uploadedFile->getClientOriginalName(),
        ]);

        $this->addFlash('success', 'PDF importe. Tu peux maintenant le signer.');

        return $this->redirectToRoute('app_pdf_sign_editor');
    }

    #[Route('/preview', name: 'app_pdf_sign_preview', methods: ['GET'])]
    public function preview(SessionInterface $session): Response
    {
        $uploadedPdf = $session->get(self::SESSION_KEY);

        if (!is_array($uploadedPdf) || !isset($uploadedPdf['path']) || !is_string($uploadedPdf['path']) || !is_file($uploadedPdf['path'])) {
            throw $this->createNotFoundException('Aucun fichier PDF importe.');
        }

        $response = new BinaryFileResponse($uploadedPdf['path']);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $uploadedPdf['originalName'] ?? 'document.pdf');

        return $response;
    }

    #[Route('/sign', name: 'app_pdf_sign_sign', methods: ['POST'])]
    public function sign(Request $request, SessionInterface $session): Response
    {
        $uploadedPdf = $session->get(self::SESSION_KEY);

        if (!is_array($uploadedPdf) || !isset($uploadedPdf['path']) || !is_string($uploadedPdf['path']) || !is_file($uploadedPdf['path'])) {
            $this->addFlash('error', 'Importe un PDF avant de le signer.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $signaturesData = (string) $request->request->get('signaturesData', '');
        $rawSignerName = (string) $request->request->get('digitalSignerName', '');
        $signerName = $rawSignerName !== '' ? mb_substr(strip_tags($rawSignerName), 0, 128) : null;

        // Require at least one visual signature OR a digital signature
        if ($signaturesData === '' && $signerName === null) {
            $this->addFlash('error', 'Ajoute au moins une signature avant de continuer.');

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $engine = $request->request->get('signEngine') === PdfSigner::ENGINE_CLASSIC
            ? PdfSigner::ENGINE_CLASSIC
            : PdfSigner::ENGINE_PYHANKO;

        $digitalPosition = null;
        if ($signerName !== null) {
            $rawPage = $request->request->get('digitalSignPage', '');
            $rawX = $request->request->get('digitalSignXRatio', '');
            $rawY = $request->request->get('digitalSignYRatio', '');
            $rawW = $request->request->get('digitalSignWidthRatio', '');

            if ($rawPage !== '' && $rawX !== '' && $rawY !== '' && $rawW !== '') {
                $digitalPosition = [
                    'page' => max(1, (int) $rawPage),
                    'xRatio' => (float) $rawX,
                    'yRatio' => (float) $rawY,
                    'widthRatio' => (float) $rawW,
                ];
            }
        }

        try {
            $decodedSignatures = $signaturesData !== ''
                ? json_decode($signaturesData, true, 512, JSON_THROW_ON_ERROR)
                : [];

            if (!is_array($decodedSignatures)) {
                $this->addFlash('error', 'Ajoute au moins une signature avant de continuer.');

                return $this->redirectToRoute('app_pdf_sign_editor');
            }

            /** @var array<int, array<string, mixed>> $decodedSignatures */
            $signedPath = $this->pdfSigner->sign($uploadedPdf['path'], $decodedSignatures, $signerName, $digitalPosition, $engine);
        } catch (\Throwable $e) {
            $this->addFlash('error', sprintf('Impossible de signer ce PDF : %s', $e->getMessage()));

            return $this->redirectToRoute('app_pdf_sign_editor');
        }

        $downloadName = sprintf(
            '%s-signed.pdf',
            pathinfo((string) ($uploadedPdf['originalName'] ?? 'document'), PATHINFO_FILENAME),
        );

        $response = new BinaryFileResponse($signedPath);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $downloadName);
        $response->deleteFileAfterSend(true);

        $this->filesystem->remove($uploadedPdf['path']);
        $session->remove(self::SESSION_KEY);

        return $response;
    }

    #[Route('/reset', name: 'app_pdf_sign_reset', methods: ['POST'])]
    public function reset(SessionInterface $session): Response
    {
        $uploadedPdf = $session->get(self::SESSION_KEY);

        if (is_array($uploadedPdf) && isset($uploadedPdf['path']) && is_string($uploadedPdf['path']) && is_file($uploadedPdf['path'])) {
            $this->filesystem->remove($uploadedPdf['path']);
        }

        $session->remove(self::SESSION_KEY);
        $this->addFlash('success', 'Le document courant a ete retire.');

        return $this->redirectToRoute('app_pdf_sign_editor');
    }

    #[Route('/robots.txt', name: 'app_robots', methods: ['GET'])]
    public function robots(Request $request): Response
    {
        $content = implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /upload',
            'Disallow: /preview',
            'Disallow: /reset',
            'Sitemap: ' . $request->getSchemeAndHttpHost() . '/sitemap.xml',
            '',
        ]);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    #[Route('/sitemap.xml', name: 'app_sitemap', methods: ['GET'])]
    public function sitemap(Request $request): Response
    {
        $url = htmlspecialchars(
            $request->getSchemeAndHttpHost() . $this->generateUrl('app_pdf_sign_index'),
            ENT_XML1 | ENT_QUOTES,
            'UTF-8',
        );
        $content = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
              <url>
                <loc>{$url}</loc>
                <changefreq>monthly</changefreq>
                <priority>1.0</priority>
              </url>
            </urlset>
            XML;

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
