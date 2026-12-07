<?php

namespace App\Controller\Admin;

use App\Services\CalendarWriteAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class WriteAccessController extends AbstractController
{
    #[Route('/write-access', name: 'write_access')]
    public function writeAccess(Request $request, CalendarWriteAccess $writeAccess): Response
    {
        $includeAdmins = $request->query->getBoolean('admins');

        return $this->render('write_access/index.html.twig', [
            'calendars' => $writeAccess->collect($includeAdmins),
            'includeAdmins' => $includeAdmins,
        ]);
    }
}
