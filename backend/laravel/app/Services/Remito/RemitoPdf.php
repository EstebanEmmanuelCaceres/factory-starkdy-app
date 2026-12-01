<?php

namespace App\Services\Remito;

use FPDF;

/**
 * Dibuja el remito en PDF (A4 vertical) con FPDF. No conoce la base ni el almacenamiento:
 * recibe los datos ya armados (RemitoDatosResource + emisor) y devuelve los bytes del PDF.
 *
 * Diseño: encabezado con el emisor y el logo, título, tabla CANTIDAD / DESCRIPCIÓN / NOTA con marca de agua
 * de fondo, y al pie el cliente y "REVISADO POR:". Si los productos no entran, la tabla sigue en otra hoja.
 */
class RemitoPdf extends FPDF
{
    private const MARGEN = 24;              // mm, izquierda y derecha
    private const ANCHO = 162;              // mm, ancho útil (210 - 2 * 24)
    private const COLUMNAS = [26, 111, 25]; // cantidad, descripción, nota
    private const ALTO_MINIMO = 12.5;       // mm, alto de una fila
    private const TABLA_PRIMERA_HOJA = 69;  // mm, donde empieza la tabla en la primera hoja
    private const TABLA_OTRAS_HOJAS = 34;   // mm, donde empieza en las siguientes
    private const FIN_TABLA = 255;          // mm, desde acá las filas pasan a la hoja siguiente

    /** @var array<string, mixed> */
    private array $datos = [];

    /**
     * Datos del próximo remito al generar varios en un mismo PDF: se aplican en Header()
     * después de que FPDF dibuje el Footer() de la última hoja del remito anterior.
     *
     * @var array<string, mixed>|null
     */
    private ?array $siguienteDatos = null;

    /**
     * @param array{codigo: string, cliente: array{empresa: ?string, contacto: ?string}, lineas: array<int, array{cantidad: int, producto: string, atributos: array<int, array{etiqueta: string, valor: string}>}>, emisor: array{razon_social: string, cuit: string, lugar: string, web: string}} $datos
     * @return string bytes del PDF
     */
    public static function generar(array $datos, string $logo, string $marcaAgua): string
    {
        return self::generarLote([$datos], $logo, $marcaAgua);
    }

    /**
     * Dibuja uno o varios remitos en un único PDF (cada pedido empieza en una hoja nueva).
     *
     * @param array<int, array{codigo: string, cliente: array{empresa: ?string, contacto: ?string}, lineas: array<int, array{cantidad: int, producto: string, atributos: array<int, array{etiqueta: string, valor: string}>}>, emisor: array{razon_social: string, cuit: string, lugar: string, web: string}}> $listaDatos
     * @return string bytes del PDF
     */
    public static function generarLote(array $listaDatos, string $logo, string $marcaAgua): string
    {
        if ($listaDatos === []) {
            throw new \InvalidArgumentException('Se requiere al menos un remito para generar el PDF.');
        }

        $pdf = new self('P', 'mm', 'A4');
        $pdf->SetMargins(self::MARGEN, 10, self::MARGEN);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCreator('StarkDy', true); // true: texto ya en UTF-8 (evita utf8_encode, obsoleta desde PHP 8.2)
        $titulo = count($listaDatos) === 1
            ? "Remito {$listaDatos[0]['codigo']}"
            : 'Remitos (' . count($listaDatos) . ')';
        $pdf->SetTitle($titulo, true);

        foreach ($listaDatos as $datos) {
            $pdf->siguienteDatos = $datos + ['logo' => $logo, 'marca_agua' => $marcaAgua];
            $pdf->AddPage();
            $pdf->titulo();
            $pdf->SetY(self::TABLA_PRIMERA_HOJA);
            $pdf->encabezadoTabla();
            foreach ($datos['lineas'] as $linea) {
                $pdf->fila($linea);
            }
        }

        return $pdf->Output('S');
    }

    // FPDF llama a Header() y Footer() solo en cada hoja
    public function Header(): void
    {
        if ($this->siguienteDatos !== null) {
            $this->datos = $this->siguienteDatos;
            $this->siguienteDatos = null;
        }

        $this->marcaDeAgua();

        $emisor = $this->datos['emisor'];
        $this->SetFont('Helvetica', '', 9);
        $this->SetTextColor(0);
        $this->SetXY(self::MARGEN, 11);
        $this->Cell(90, 4.5, $this->t($emisor['razon_social']));
        $this->SetXY(self::MARGEN, 16);
        $this->Cell(90, 4.5, $this->t($emisor['cuit']));

        // Logo a la derecha, alineado con el borde de la tabla
        $ancho = 66;
        $this->Image($this->datos['logo'], self::MARGEN + self::ANCHO - $ancho, 10.5, $ancho);
    }

    public function Footer(): void
    {
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(0);

        $this->SetXY(self::MARGEN, 270);
        $this->MultiCell(100, 4, $this->t('CLIENTE: ' . $this->nombreCliente()));

        $this->SetXY(self::MARGEN + self::ANCHO - 80, 280);
        $this->Cell(80, 4, $this->t('REVISADO POR:'), 0, 0, 'R');
    }

    private function titulo(): void
    {
        $this->SetTextColor(0);
        $this->SetFont('Helvetica', '', 8);
        $this->SetXY(self::MARGEN, 36);
        $this->Cell(80, 4, $this->t($this->datos['emisor']['lugar']));

        $this->SetFont('Helvetica', '', 28);
        $this->SetXY(self::MARGEN, 41);
        $this->Cell(self::ANCHO, 12, 'REMITO', 0, 0, 'C');

        $this->SetFont('Helvetica', 'B', 8);
        $this->SetXY(self::MARGEN, 54);
        $this->Cell(self::ANCHO, 4, $this->t('Documento no válido como factura.'), 0, 0, 'C');

        // El código identifica el documento, ya que el remito se guarda y se vuelve a bajar
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(110);
        $this->SetXY(self::MARGEN, 59);
        $this->Cell(self::ANCHO, 4, $this->t("Pedido {$this->datos['codigo']}"), 0, 0, 'C');
        $this->SetTextColor(0);
    }

    private function encabezadoTabla(): void
    {
        $this->SetFont('Helvetica', 'B', 8);
        $this->SetTextColor(0);
        $this->SetDrawColor(0);
        $this->SetLineWidth(0.2);
        $this->SetX(self::MARGEN);

        foreach (['CANTIDAD', $this->t('DESCRIPCIÓN'), 'NOTA'] as $i => $titulo) {
            $this->Cell(self::COLUMNAS[$i], self::ALTO_MINIMO, $titulo, 1, 0, 'C');
        }
        $this->Ln(self::ALTO_MINIMO);
    }

    /**
     * @param array{cantidad: int, producto: string, atributos: array<int, array{etiqueta: string, valor: string}>} $linea
     */
    private function fila(array $linea): void
    {
        $producto = $this->t($linea['producto']);
        $detalle = $this->t(implode(' · ', array_map(fn($a) => "{$a['etiqueta']}: {$a['valor']}", $linea['atributos'])));
        $anchoTexto = self::COLUMNAS[1] - 4;

        // El alto de la fila crece con las líneas de texto que ocupen el producto y sus atributos
        $this->SetFont('Helvetica', '', 9);
        $alto = 3.5 + $this->contarLineas($anchoTexto, $producto) * 4.4;
        if ($detalle !== '') {
            $this->SetFont('Helvetica', '', 7.5);
            $alto += $this->contarLineas($anchoTexto, $detalle) * 3.6;
        }
        $alto = max(self::ALTO_MINIMO, $alto + 2);

        if ($this->GetY() + $alto > self::FIN_TABLA) {
            $this->AddPage();
            $this->SetY(self::TABLA_OTRAS_HOJAS);
            $this->encabezadoTabla();
        }

        $x = self::MARGEN;
        $y = $this->GetY();
        $this->SetDrawColor(0);
        foreach (self::COLUMNAS as $ancho) {
            $this->Rect($x, $y, $ancho, $alto);
            $x += $ancho;
        }

        $this->SetTextColor(0);
        $this->SetFont('Helvetica', '', 9);
        $this->SetXY(self::MARGEN + 2, $y + 3.2);
        $this->Cell(self::COLUMNAS[0] - 4, 4.4, (string) $linea['cantidad']);

        $this->SetXY(self::MARGEN + self::COLUMNAS[0] + 2, $y + 3.2);
        $this->MultiCell($anchoTexto, 4.4, $producto, 0, 'L');
        if ($detalle !== '') {
            $this->SetFont('Helvetica', '', 7.5);
            $this->SetTextColor(110);
            $this->SetX(self::MARGEN + self::COLUMNAS[0] + 2);
            $this->MultiCell($anchoTexto, 3.6, $detalle, 0, 'L');
            $this->SetTextColor(0);
        }

        $this->SetY($y + $alto);
    }

    // Logo grande y tenue detrás de todo, con la web debajo (el logo ya viene aclarado)
    private function marcaDeAgua(): void
    {
        $this->Image($this->datos['marca_agua'], self::MARGEN, 128, self::ANCHO);

        // La web se escala para ocupar todo el ancho; "DY" va en rosa pálido como en el logo
        $partes = [['WWW.STARK', [200, 200, 200]], ['DY', [243, 196, 196]], ['.COM.AR', [200, 200, 200]]];
        $this->SetFont('Helvetica', 'BI', 20);
        $ancho = array_sum(array_map(fn($p) => $this->GetStringWidth($p[0]), $partes));
        $this->SetFont('Helvetica', 'BI', 20 * self::ANCHO / $ancho);

        $this->SetXY(self::MARGEN, 148);
        foreach ($partes as [$texto, [$r, $g, $b]]) {
            $this->SetTextColor($r, $g, $b);
            $this->Cell($this->GetStringWidth($texto), 10, $texto);
        }
        $this->SetTextColor(0);
    }

    private function nombreCliente(): string
    {
        ['empresa' => $empresa, 'contacto' => $contacto] = $this->datos['cliente'];

        return match (true) {
            $empresa && $contacto && $empresa !== $contacto => "{$empresa} ({$contacto})",
            (bool) $empresa => $empresa,
            (bool) $contacto => $contacto,
            default => 'Sin cliente',
        };
    }

    /**
     * Cantidad de líneas que ocupa un texto en un ancho dado, con la fuente actual
     * (FPDF no lo ofrece: se necesita para calcular el alto de la fila antes de dibujarla).
     */
    private function contarLineas(float $ancho, string $texto): int
    {
        $lineas = 0;
        foreach (explode("\n", $texto) as $parrafo) {
            $lineas++;
            $actual = '';
            foreach (preg_split('/\s+/', trim($parrafo)) as $palabra) {
                $prueba = $actual === '' ? $palabra : "{$actual} {$palabra}";
                if ($actual !== '' && $this->GetStringWidth($prueba) > $ancho) {
                    $lineas++;
                    $actual = $palabra;
                } else {
                    $actual = $prueba;
                }
            }
            // Una palabra más ancha que la celda se parte en varias líneas
            $lineas += max(0, (int) ceil($this->GetStringWidth($actual) / $ancho) - 1);
        }

        return $lineas;
    }

    // Las fuentes estándar de FPDF son Latin-1: el texto UTF-8 se convierte (tildes y ñ se conservan)
    private function t(string $texto): string
    {
        return mb_convert_encoding($texto, 'Windows-1252', 'UTF-8');
    }
}
