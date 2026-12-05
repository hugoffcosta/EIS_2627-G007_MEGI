<?php
/**
 * Camada de Acesso a Dados (DAL) - categorias de produto (tabela category).
 *
 * As categorias estão na base de dados e não no código: para criar uma nova
 * basta um INSERT na tabela, sem mexer no PHP nem no JavaScript.
 */

require_once __DIR__ . '/Database.php';

class CategoryDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Categorias que o cliente pode escolher (ativas), pela ordem do ID. */
    public function findActive(): array
    {
        $stmt = $this->db->prepare(
            'SELECT category_id, name FROM category WHERE is_active = 1 ORDER BY category_id'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** true se a categoria existe e está ativa. */
    public function isActive(int $categoryId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM category WHERE category_id = ? AND is_active = 1');
        $stmt->execute([$categoryId]);
        return $stmt->fetchColumn() !== false;
    }
}
