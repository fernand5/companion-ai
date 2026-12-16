<?php

/*
 * Neutral Latin American Spanish (tú). Same keys and the same :placeholders as lang/en/errors.php.
 */
return [
    'http' => [
        'unauthenticated' => 'No has iniciado sesión.',
        'forbidden' => 'No tienes permiso para hacer esto.',
        'not_found' => 'No se encontró lo que buscas.',
        'method_not_allowed' => 'Método no permitido.',
        'too_many_attempts' => 'Demasiados intentos. Inténtalo de nuevo en un momento.',
        'server_error' => 'Error del servidor. Inténtalo de nuevo en un momento.',
    ],

    'auth' => [
        'logged_out' => 'Sesión cerrada.',
    ],

    'ai_access' => [
        'age_unconfirmed' => 'El coach de IA está desactivado para esta cuenta hasta que se confirme que su titular tiene 18 años o más.',
        'restricted' => 'El coach de IA no está disponible para esta cuenta.',
        'profile_under_18' => 'El coach de IA está desactivado porque la edad de este perfil es menor de 18 años.',
        'notice_not_accepted' => 'Lee y acepta el aviso del coach de IA para usarlo.',
    ],

    'consent' => [
        'documents_required' => 'Lee y acepta los términos, el aviso de privacidad y el aviso del coach de IA vigentes para continuar.',
        'age_confirmation_unavailable' => 'Esta cuenta no puede confirmar su propia edad. Contacta a la persona que administra este servicio.',
        'stale' => 'Estos documentos cambiaron mientras los leías. Recarga la página y lee la nueva versión.',
    ],

    'account' => [
        'deletion_unavailable' => 'La eliminación de cuentas aún no está disponible. Contacta a la persona que administra este servicio.',
        'deletion_restricted' => 'Esta cuenta no se puede eliminar desde aquí. Contacta a la persona que administra este servicio.',
        'wrong_password' => 'Esa contraseña no es correcta.',
        'deleted' => 'Tu cuenta y sus datos han sido eliminados.',
    ],

    'profile' => [
        'limitations_exclusive' => 'Elige "ninguna" o "prefiero no decirlo", o indica zonas concretas, pero no ambas cosas.',
        'onboarding_incomplete' => 'Faltan algunas respuestas obligatorias: tu nivel, tu objetivo principal y la pregunta sobre limitaciones.',
    ],

    'recovery' => [
        'sent' => 'Si existe una cuenta con ese correo, te llegará un enlace para restablecerla. Funciona una sola vez y caduca en :minutes minutos.',
        'unavailable' => 'La recuperación de contraseña aún no está disponible. Contacta a la persona que administra este servicio.',
        'invalid_token' => 'Este enlace no es válido o ya caducó. Solicita uno nuevo.',
        'reset_done' => 'Tu contraseña ha sido cambiada. Inicia sesión con la nueva contraseña.',
    ],

    'coach' => [
        'busy' => 'Tu coach sigue trabajando en tu mensaje anterior; espera primero su respuesta.',
    ],

    'provider' => [
        'not_configured' => 'El coach de IA aún no está configurado. Define AI_API_KEY en el archivo .env del backend.',
        'rate_limited' => 'Tu coach alcanzó su límite de solicitudes por ahora; espera un momento e inténtalo de nuevo.',
        'unavailable' => 'El coach de IA no está disponible por el momento; inténtalo de nuevo en un momento.',
    ],

    'exercise_demo' => [
        'unavailable' => 'No hay una demostración disponible para este ejercicio.',
        'failed' => 'La demostración del ejercicio no está disponible en este momento.',
    ],

    'progression' => [
        'unavailable' => 'Las sugerencias de progresión no están disponibles por el momento. Inténtalo de nuevo más tarde.',
        'restricted' => 'Las sugerencias de carga no están disponibles para esta cuenta.',
    ],

    'weekly_plan' => [
        'already_covered' => 'Esta semana ya refleja tu horario recurrente.',
        'incomplete_decision' => 'No se pudo actualizar el plan semanal porque la decisión estaba incompleta. Inténtalo de nuevo.',
        'nothing_changed' => 'No se cambió nada en tu plan.',
        'failed' => 'No se pudo actualizar el plan semanal. Revisa los cambios e inténtalo de nuevo.',
    ],

    'validation' => [
        'only_proposal' => 'Solo se puede enviar la propuesta.',
        'set_needs_value' => 'Cada serie necesita repeticiones, peso o duración.',
        'plan_has_performance' => 'Este día ya tiene un entrenamiento registrado, por lo que su plan ya no se puede reemplazar.',
        'plan_started' => 'El entrenamiento de este día ya se inició o se completó, por lo que su plan ya no se puede reemplazar.',
        'exercise_not_pending' => 'Este ejercicio ya no está pendiente, por lo que su objetivo ya no se puede cambiar.',
        'record_one_set' => 'Registra al menos una serie completada, o marca el ejercicio como omitido.',
        'date_in_future' => 'La fecha de registro no puede estar en el futuro: esto registra algo que ya ocurrió. Las sesiones próximas van en el horario o en el plan.',
        'date_outside_range' => 'La fecha :date está fuera de los días que se pueden planificar (:start a :end).',
        'date_outside_week' => 'La fecha :date está fuera de la semana actual (:start a :end).',
        'invalid_steps' => 'Los pasos deben ser un número entero de 0 a 200.000.',
        'restore_recorded_again' => 'El plan del :date se volvió a registrar después de quitar este entrenamiento, así que no se restauró.',
        'restore_skipped_since' => 'Un ejercicio del :date se omitió después de quitar este entrenamiento. Restablécelo primero y luego restáuralo.',
        'plan_has_set_aside_values' => 'Este día tiene series que anotaste y luego desmarcaste. Regístralas o descártalas antes de reemplazar el plan.',
        'voiding_unavailable' => 'Por ahora no se pueden quitar ni restaurar registros.',
        'entry_already_removed' => 'Ese registro ya se había guardado y después se eliminó.',
    ],
];
