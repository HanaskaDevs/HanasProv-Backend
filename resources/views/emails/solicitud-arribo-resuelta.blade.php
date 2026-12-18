<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Portal de Proveedores Hanaska</title>
</head>
<body style="margin:0; padding:0; background-color:#eef2f4; font-family:Arial, Helvetica, sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#eef2f4; padding:32px 16px;">
  <tr>
    <td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px; background-color:#ffffff; border-radius:12px; overflow:hidden; box-shadow:0 2px 12px rgba(20,40,49,0.08);">

        <tr>
          <td style="height:5px; background-color:{{ $aprobada ? '#2f7a4d' : '#772125' }}; line-height:5px; font-size:0;">&nbsp;</td>
        </tr>

        <tr>
          <td align="center" style="padding:32px 32px 8px 32px;">
            <img src="{{ $message->embed(public_path('images/logo-hanaska.png')) }}" alt="Hanaska" width="140" style="display:block; max-width:140px; height:auto;">
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:0 32px 24px 32px;">
            <p style="margin:0; font-size:12px; letter-spacing:1px; text-transform:uppercase; color:#274E61; font-weight:bold;">
              Portal de Proveedores Hanaska
            </p>
          </td>
        </tr>

        <tr>
          <td style="padding:0 32px 8px 32px;">
            <p style="margin:0 0 16px 0; font-size:15px; color:#142831;">Hola,</p>
            <p style="margin:0 0 16px 0; font-size:15px; line-height:1.6; color:#142831;">
              La solicitud de arribo de <strong>{{ $nombreProveedor }}</strong> ya la
              <strong>{{ $aprobada ? 'aprobó' : 'rechazó' }} {{ $resueltoPor }}</strong> a las {{ $horaResolucion }}.
              No tienes que hacer nada.
            </p>
          </td>
        </tr>

        <tr>
          <td style="padding:0 32px 24px 32px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f5f7f8; border-radius:8px; border:1px solid #e2e8ea;">
              <tr>
                <td style="padding:16px;">
                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                    <tr>
                      <td style="font-size:13px; color:#6b7c82; padding:4px 0;">Hora programada</td>
                      <td align="right" style="font-size:14px; color:#142831; padding:4px 0;">{{ $horaProgramada }}</td>
                    </tr>
                    @if (! empty($clasificaciones))
                    <tr>
                      <td style="font-size:13px; color:#6b7c82; padding:4px 0;">Clasificación</td>
                      <td align="right" style="font-size:14px; color:#142831; padding:4px 0;">{{ $clasificaciones }}</td>
                    </tr>
                    @endif
                    <tr>
                      <td style="font-size:13px; color:#6b7c82; padding:4px 0;">Resultado</td>
                      <td align="right" style="font-size:14px; font-weight:bold; color:{{ $aprobada ? '#2f7a4d' : '#772125' }}; padding:4px 0;">{{ $aprobada ? 'Aprobada' : 'Rechazada' }}</td>
                    </tr>
                    @if (! $aprobada && ! empty($motivo))
                    <tr>
                      <td colspan="2" style="font-size:13px; color:#142831; padding:8px 0 0 0;">Motivo: {{ $motivo }}</td>
                    </tr>
                    @endif
                  </table>
                </td>
              </tr>
            </table>
          </td>
        </tr>

        <tr>
          <td align="center" style="padding:20px 32px; background-color:#f5f7f8; border-top:1px solid #e2e8ea;">
            <p style="margin:0; font-size:11px; color:#9aa7ab;">
              © {{ date('Y') }} Hanaska · Portal de Proveedores
            </p>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
