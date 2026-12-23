<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class AgreementPdfRenderer
{
    private const MAX_PDF_BYTES = 16 * 1024 * 1024;

    public function render(string $html, string $workRoot, ?string $configuredBrowser = null): string
    {
        $browser = $this->browser($configuredBrowser);
        if (!function_exists('proc_open')) {
            throw new RuntimeException('PHP process execution is unavailable.');
        }
        if (!is_dir($workRoot) && !@mkdir($workRoot,0700,true) && !is_dir($workRoot)) {
            throw new RuntimeException('The private PDF work directory is not writable.');
        }
        $root=realpath($workRoot);
        if ($root===false || !is_writable($root)) {
            throw new RuntimeException('The private PDF work directory is not writable.');
        }
        $dir=$root.DIRECTORY_SEPARATOR.'agreement-'.bin2hex(random_bytes(16));
        if (!@mkdir($dir,0700)) throw new RuntimeException('Unable to create an isolated PDF work directory.');
        $input=$dir.DIRECTORY_SEPARATOR.'document.html';
        $output=$dir.DIRECTORY_SEPARATOR.'document.pdf';
        $profile=$dir.DIRECTORY_SEPARATOR.'browser';
        $process=null;
        try {
            if (file_put_contents($input,$html,LOCK_EX)!==strlen($html)) {
                throw new RuntimeException('Could not write temporary printable document.');
            }
            // A fresh browser profile, no external HTML request, no login/session
            // cookies and no shell interpolation. The Chromium sandbox stays enabled.
            $process=new Process([
                $browser,
                '--headless=new',
                '--disable-gpu',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-component-update',
                '--disable-sync',
                '--disable-breakpad',
                '--no-first-run',
                '--no-default-browser-check',
                '--no-pdf-header-footer',
                '--user-data-dir='.$profile,
                '--print-to-pdf='.$output,
                $this->fileUrl($input),
            ],$dir);
            $process->setTimeout(25);
            $process->disableOutput();
            $process->run();
            clearstatcache(true,$output);
            $size=is_file($output)?filesize($output):false;
            if (!$process->isSuccessful() || $size===false || $size<100 || $size>self::MAX_PDF_BYTES) {
                throw new RuntimeException('The browser could not produce a valid agreement PDF.');
            }
            $pdf=file_get_contents($output);
            if ($pdf===false || !str_starts_with($pdf,'%PDF-') || !str_contains(substr($pdf,-1024),'%%EOF')) {
                throw new RuntimeException('Invalid PDF output.');
            }
            return $pdf;
        } catch (Throwable $e) {
            // Never include the source document, browser output or temp path in the public error.
            throw new RuntimeException('Agreement PDF generation failed. Check the browser installation, PHP process access and server logs.',0,$e);
        } finally {
            if ($process && $process->isRunning()) $process->stop(0.5);
            // Remove private document bytes first even if a browser profile is briefly locked.
            @unlink($input);
            @unlink($output);
            $fs=new Filesystem();
            for ($attempt=0;$attempt<3 && is_dir($dir);$attempt++) {
                $fs->deleteDirectory($dir);
                if (is_dir($dir)) usleep(100000);
            }
            if (is_dir($dir)) {
                // Server operators may need to remove a stranded private directory after a crash.
                error_log('Agreement PDF: private temporary directory cleanup incomplete.');
            }
        }
    }

    public function browser(?string $configured=null): string
    {
        if ($configured!==null && trim($configured)!=='') {
            $path=$this->validBrowser(trim($configured));
            if ($path!==null) return $path;
            throw new RuntimeException('AGREEMENT_PDF_BROWSER does not point to an executable Chrome/Edge/Chromium installation.');
        }
        $candidates=[];
        if (PHP_OS_FAMILY==='Windows') {
            $programs=array_unique(array_filter([getenv('ProgramFiles'),getenv('ProgramFiles(x86)'),getenv('ProgramW6432'),getenv('LOCALAPPDATA'),'C:\\Program Files','C:\\Program Files (x86)']));
            foreach ($programs as $dir) {
                $candidates[]=$dir.'\\Google\\Chrome\\Application\\chrome.exe';
                $candidates[]=$dir.'\\Microsoft\\Edge\\Application\\msedge.exe';
                $candidates[]=$dir.'\\Chromium\\Application\\chrome.exe';
            }
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $candidates=['/Applications/Google Chrome.app/Contents/MacOS/Google Chrome','/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge','/Applications/Chromium.app/Contents/MacOS/Chromium'];
        } else {
            $candidates=['/usr/bin/google-chrome-stable','/usr/bin/google-chrome','/usr/bin/chromium','/usr/bin/chromium-browser','/usr/bin/microsoft-edge-stable','/usr/bin/microsoft-edge','/usr/local/bin/chromium','/usr/local/bin/google-chrome'];
        }
        foreach ($candidates as $candidate) {
            $path=$this->validBrowser($candidate);
            if ($path!==null) return $path;
        }
        throw new RuntimeException('No supported browser found. Install Chrome/Edge/Chromium or configure AGREEMENT_PDF_BROWSER.');
    }

    private function validBrowser(string $path): ?string
    {
        $real=realpath($path);
        if ($real===false || !is_file($real)) return null;
        if (PHP_OS_FAMILY==='Windows') return strtolower(pathinfo($real,PATHINFO_EXTENSION))==='exe'?$real:null;
        return is_executable($real)?$real:null;
    }

    private function fileUrl(string $path): string
    {
        $path=str_replace('\\','/',$path);
        $encoded=implode('/',array_map('rawurlencode',explode('/',$path)));
        if (preg_match('/^[A-Za-z]:\//',$path)) {
            return 'file:///'.substr($path,0,2).substr($encoded,4);
        }
        if (!str_starts_with($path,'/') || str_starts_with($path,'//')) {
            throw new RuntimeException('A local absolute PDF work path is required.');
        }
        return 'file://'.$encoded;
    }
}
