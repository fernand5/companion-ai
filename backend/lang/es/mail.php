<?php

/* Texto de los correos que envía la aplicación. Mismas claves y :marcadores que lang/en/mail.php. */
return [
    'reset' => [
        'subject' => 'Restablece tu contraseña de Fitness Companion',
        'greeting' => 'Hola, :name:',
        'intro' => 'Recibimos una solicitud para restablecer la contraseña de tu cuenta.',
        'action' => 'Elegir una nueva contraseña',
        'expiry' => 'Este enlace funciona una sola vez y caduca en :minutes minutos.',
        'ignore' => 'Si no lo solicitaste, ignora este correo: tu contraseña no cambia.',
        'fallback' => 'Si el botón no funciona, copia esta dirección en tu navegador:',
        'signoff' => 'Fitness Companion',
    ],
];
